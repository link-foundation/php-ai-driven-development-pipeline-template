# Issue 94 · PR 95

## Scope and verification plan

Baseline `ede2982` includes #48, #72, #75, #79, #83 and #88 through #91 plus #93. See [issue snapshot](issue.json) and [discussion](comments.json). GitHub returned no sub-issues, required cross-repository work, inline comments, reviews or PR conversation at intake. The issue lists #92 as the remaining conflicting npm group. Its [two groups of twelve](dependabot.md) are superseded by refreshing both manifests against the same registry snapshot. The only other initial PR change was a generated placeholder.

| Requirement | Options and selected approach | Verification |
|---|---|---|
| Diagnose every red default check and keep merged changes | Compare failing PR checks with runs at the actual merge SHA. Reproduce audits against the original locks and clean installs. | [Failure evidence](failures.md), two npm audits and locked CI installs |
| PHP including tools, floor, lock and release | Keep PHP 8.5 consumers supported and add 8.6. Raise all three development floors and run Composer update with all dependencies. Use a patch changeset per CONTRIBUTING. | [Packagist](php.md), Composer validate, lint, PHPStan, file size, PHPUnit and audit |
| Python including docs, optional and build requirements | Existing pyproject and docs floors match PyPI. Upgrade the full uv pip compile graph for Python 3.15 and install directly from it. | [PyPI](python.md), Ruff, mypy, pytest, build, Twine, Sphinx, pip-audit |
| JavaScript and TypeScript including #92, both examples and all runtimes | Re-resolve both npm graphs with npm-check-updates and npm 12. Seed Deno from the new npm lock. Avoid fresh resolution on runners. | [npm and Deno](npm.md), frozen installs, Node/Bun/Deno tests, ESLint, Prettier, jscpd, Secretlint, pack, web build, mobile sync, Electron package, three audits |
| .NET including SDK, TFM, NuGet central packages and docfx | Retain net11.0 and the two existing 11.0.101 SDK manifests. Align all setup steps and restore both locks with central transitive pinning. | [NuGet](nuget.md), locked root restore, build, MTP, coverage, format, pack, script tests, docfx, transitive audit |
| Actions including nested workflows, composites, base images and tool inputs | Resolve stable releases, distinguish CodeQL action releases from bundles and compare SHA pins with their upstream refs. | [GitHub](actions.md), workflow freshness, actionlint, zizmor, CodeQL and dependency review |
| Infrastructure and Shell | Inspect all three pre-commit files, embedded pytest pins, shell commands and workflow bootstraps. There are no Terraform, Helm or submodule manifests. | [Hook tags](hooks.md), pre-commit validate-config for all three |
| Rust including pipeline scripts | Refresh both Cargo graphs, inline script declarations, edition and MSRV. Edition 2024 is current. Remove disposable Cargo updates. | [Crates](rust.md), both fmt, Clippy, test and audit runs, release build and package |
| Keep every manifest covered | Retain grouped Dependabot updates, add NuGet root and rust-toolchain. Existing nested Actions, pip, npm, dotnet-sdk, pre-commit, Composer and Cargo directories cover the manifests. | GitHub Dependabot config validation, workflow policy tests |
| Major migrations, duplication, deprecations and upstream issues | Remove obsolete preset and runtime patches, use package manager resolution and preserve required parent API lines. | [Migration notes and reports](migrations.md), package audits and integration jobs |
| Release and merge readiness | Check the branch includes main, update PR 95 and inspect current-SHA CI and reviews. | The PR remains unmerged. Only a run on main after integration can verify the default branch itself. |

## Registry snapshot · 2026-12-30

The seven linked tables group repeated lockfile instances by package and list every distinct version. A dash means the graph gained or lost that package. Parent constraints identify where the resolver must retain a separate API line. A Cargo parent names the package and release that resolves the child. No blanket major-version overrides are applied. Run `python3 experiments/issue-94/inventory.py` from the repository root to repeat the comparisons. The release checks use Packagist P2, PyPI JSON, npm latest, NuGet flat container, the crates.io sparse index and GitHub releases or tags.

| Runtime, image or workflow tool | Baseline | Latest stable | Selected and source |
|---|---|---|---|
| PHP | 8.5.12 | 8.6.1 | 8.6.1 plus 8.5.14 for compatibility and lint, php.net releases |
| Composer | 2.11.2 | 2.11.4 | 2.11.4, getcomposer.org stable PHAR |
| phpDocumentor | 3.10.0 | 3.10.0 | 3.10.0, GitHub |
| CPython | 3.15.2 | 3.15.3 | 3.15.3, python.org |
| pip | 26.3 | 26.3.1 | 26.3.1, PyPI |
| Node.js | 26.13.1 | 26.15.1 | 26.15.1, nodejs.org dist index. Exclude 27 alpha. |
| npm | 12.2.2 | 12.2.3 | 12.2.3, npm |
| Bun | 1.4.4 | 1.5.0 | 1.5.0, npm |
| Deno | 2.9.8 | 2.9.10 | 2.9.10, npm |
| Playwright Noble | 1.65.1 | 1.66.1 | 1.66.1, Microsoft Container Registry |
| Temurin | 24.0.2+12 | 27.0.1.1+4 | 27.0.1+100000004, Adoptium API semver for Gradle 9.8.2 |
| .NET SDK | 11.0.100 / 11.0.101 | 11.0.101 | 11.0.101, Microsoft releases index |
| Rust | 1.100.0 | 1.101.0 | 1.101.0, static.rust-lang.org stable manifest |
| cargo-audit | 0.23.0 | 0.23.0 | 0.23.0, crates.io |
| cargo-llvm-cov | 0.9.1 | 0.9.4 | 0.9.4, crates.io |
| actionlint | 1.7.12 | 1.7.12 | 1.7.12, GitHub release with existing digest |
| zizmor | 1.33.1 | 1.34.0 | 1.34.0 in action and pipx, PyPI |
| Ubuntu hosted runner | 26.04 | 26.04 | 26.04, GitHub hosted images |
