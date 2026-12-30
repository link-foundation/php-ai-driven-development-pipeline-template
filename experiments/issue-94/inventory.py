"""Compare the issue baseline and working tree against stable registry versions."""

import concurrent.futures
import json
import os
import pathlib
import re
import subprocess
import tomllib
from collections import defaultdict

P = pathlib.Path
T = P("docs/case-studies/issue-1/data/templates")
D = P("dev/log/issues/94/pulls/95")
D.mkdir(parents=True, exist_ok=True)
cache = os.environ.get("INVENTORY_CACHE")
if cache:
    P(cache).mkdir(parents=True, exist_ok=True)
rows = defaultdict(lambda: [set(), set()])
for i in range(2):

    def read(p, i=i):
        return (
            P(p).read_text()
            if i
            else subprocess.check_output(
                ["git", "show", "ede2982:" + str(p)], text=True
            )
        )

    def add(eco, name, v, i=i):
        rows[eco, name][i].add(v)

    for p in json.loads(read("composer.lock"))["packages-dev"]:
        add("php", p["name"], p["version"].lstrip("v"))
    for n, v in re.findall(
        r"^([\w.-]+)==([^\s]+)", read(T / "python/requirements.lock"), re.MULTILINE
    ):
        add("python", n, v)
    for path in ["js", "js/examples/universal-app"]:
        for n, p in json.loads(read(T / path / "package-lock.json"))[
            "packages"
        ].items():
            # Private compatibility packages and their symlinks have no npm release.
            if n.startswith("node_modules/") and not p.get("link"):
                add("npm", p.get("name", n.split("node_modules/")[-1]), p["version"])
    for p in json.loads(read(T / "js/deno.lock"))["npm"]:
        n, v = re.match(r"(.+?)@([0-9][^_]*)", p).groups()
        add("npm", n, v)
    for path in ["rust", "rust/pipeline"]:
        for p in tomllib.loads(read(T / path / "Cargo.lock"))["package"]:
            if "source" in p:
                add("rust", p["name"], p["version"])
    for path in (T / "csharp").glob("*/*/packages.lock.json"):
        for n, p in json.loads(read(path))["dependencies"]["net11.0"].items():
            if "resolved" in p:
                add("nuget", n, p["resolved"])
    add(
        "nuget",
        "docfx",
        json.loads(read(T / "csharp/.config/dotnet-tools.json"))["tools"]["docfx"][
            "version"
        ],
    )
    for path in subprocess.check_output(
        ["git", "ls-files", "*.yml", "*.yaml"], text=True
    ).splitlines():
        data = read(path)
        for n, v in re.findall(r"uses: ([\w.-]+/[\w.-]+)(?:/[\w.-]+)?@(\S+)", data):
            add("actions", n, v)
        for n, v in re.findall(r"repo: https://github.com/(\S+)\s+rev: (\S+)", data):
            add("hooks", n, v)


def lookup(k):
    e, n = k
    if cache:
        f = P(cache) / (e + "-" + n.replace("/", "!"))
        if f.exists():
            return f.read_text()

    def get(url):
        return subprocess.check_output(
            ["curl", "-fsSL", "--compressed", url], stderr=subprocess.DEVNULL
        )

    try:
        if n in ("github/codeql-action", "pre-commit/mirrors-mypy"):
            endpoint = "tags" if e == "hooks" else "releases"
            tags = subprocess.check_output(
                [
                    "gh",
                    "api",
                    "repos/" + n + "/" + endpoint,
                    "--paginate",
                    "--jq",
                    ".[] | .tag_name // .name",
                ],
                text=True,
            )
            v = next(x for x in tags.splitlines() if re.fullmatch(r"v[0-9.]+", x))
        elif e in ("actions", "hooks"):
            endpoint = (
                "commits/master" if n == "dtolnay/rust-toolchain" else "releases/latest"
            )
            v = subprocess.check_output(
                [
                    "gh",
                    "api",
                    "repos/" + n + "/" + endpoint,
                    "--jq",
                    ".tag_name // .sha",
                ],
                text=True,
                stderr=subprocess.DEVNULL,
            ).strip()
        elif e == "npm":
            v = json.loads(get("https://registry.npmjs.org/" + n + "/latest"))[
                "version"
            ]
        elif e == "python":
            v = json.loads(get("https://pypi.org/pypi/" + n + "/json"))["info"][
                "version"
            ]
        elif e == "php":
            v = next(
                x["version"].lstrip("v")
                for x in json.loads(
                    get("https://repo.packagist.org/p2/" + n + ".json")
                )["packages"][n]
                if re.fullmatch("v?[0-9.]+", x["version"])
            )
        elif e == "nuget":
            v = next(
                x
                for x in reversed(
                    json.loads(
                        get(
                            "https://api.nuget.org/v3-flatcontainer/"
                            + n.lower()
                            + "/index.json"
                        )
                    )["versions"]
                )
                if "-" not in x
            )
        else:
            prefix = (
                n[:2] + "/" + n[2:4]
                if len(n) > 3
                else ("3/" + n[0] if len(n) == 3 else str(len(n)))
            )
            v = max(
                (
                    x["vers"]
                    for x in map(
                        json.loads,
                        get("https://index.crates.io/" + prefix + "/" + n).splitlines(),
                    )
                    if not x["yanked"] and "-" not in x["vers"].split("+")[0]
                ),
                key=lambda v: tuple(map(int, v.split("+")[0].split("."))),
            )
        if cache:
            f.write_text(v)
        return v
    except (subprocess.CalledProcessError, ValueError, StopIteration, KeyError):
        return "?"


parents = defaultdict(set)
for project in ["js", "js/examples/universal-app"]:
    packages = json.loads((T / project / "package-lock.json").read_text())["packages"]
    for path, package in packages.items():
        name = path.split("node_modules/")[-1] or project
        for field in ("dependencies", "optionalDependencies", "devDependencies"):
            for child, req in package.get(field, {}).items():
                if packages.get(f"{path}/node_modules/{child}", {}).get("link"):
                    continue
                parents["npm", child].add(f"{name} {req}")
for project in ["rust", "rust/pipeline"]:
    for package in tomllib.loads((T / project / "Cargo.lock").read_text())["package"]:
        for dep in package.get("dependencies", []):
            parents["rust", dep.split()[0]].add(
                package["name"] + " " + package["version"]
            )


def note(key, current, latest):
    if not current:
        return "Removed from graph"
    if current == {latest}:
        return ""
    if key == ("actions", "oven-sh/setup-bun"):
        return "Composite pins the same release by SHA"
    if key == ("nuget", "Microsoft.ApplicationInsights"):
        return "MTP telemetry 2.5.3 requires the 2.x TrackEvent API"
    if parents[key]:
        return "Parent constraints – " + ", ".join(sorted(parents[key])).replace(
            "|", "\\|"
        )
    raise ValueError((key, current, latest))


with concurrent.futures.ThreadPoolExecutor(6) as pool:
    registry = dict(zip(rows, pool.map(lookup, rows)))
for eco in ["php", "python", "npm", "nuget", "actions", "hooks", "rust"]:
    table = [
        f"# {eco} dependency inventory",
        "",
        "| Dependency | ede2982 | PR | Latest stable | Resolution notes |",
        "|---|---|---|---|---|",
    ]
    for key, (old, current) in sorted(rows.items()):
        if key[0] != eco:
            continue
        latest = registry[key]
        if not latest or latest == "?":
            raise ValueError(key)
        cells = [
            key[1],
            ", ".join(sorted(old)) or "—",
            ", ".join(sorted(current)) or "—",
            latest,
            note(key, current, latest),
        ]
        table.append("| " + " | ".join(cells) + " |")
    (D / (eco + ".md")).write_text("\n".join(table) + "\n")
