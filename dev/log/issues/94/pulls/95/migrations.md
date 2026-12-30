# Migration decisions and upstream evidence

Followed the [dependency update guide](https://github.com/link-assistant/hive-mind/blob/main/docs/DEPENDENCY-UPDATE-BEST-PRACTICES.md). The resolver tables include platform packages as well as direct, build and development dependencies. Shell scripts consume the same pinned tools. No separate Shell dependency graph was found.

## Major changes

- [Capacitor 9](https://capacitorjs.com/docs/updating/9-0) and [release notes](https://github.com/ionic-team/capacitor/releases/tag/9.0.0) move the native templates to AGP 9 and modern Swift entry points. This app generates both projects and has no checked-in platform trees, Cordova plugins or custom native entry points. The 9.2.1 CLI's android-template.tar.gz contains Gradle 9.8.2, so the old Java 24 ceiling can go. The generated template resolves the [earlier Android limitation](https://github.com/ionic-team/capacitor/pull/8667).
- [Stylistic 6](https://github.com/eslint-stylistic/eslint-stylistic/releases/tag/v6.0.0) removes several JSX rules. The template enables spaced-comment only. Node 26 satisfies the new floor.
- [Secretlint 14](https://github.com/secretlint/secretlint/blob/HEAD/docs/migrations/v13-to-v14.md) provides the recommended rules internally. Delete the deprecated external preset dependency and preserve its rule ID. [Version 15](https://github.com/secretlint/secretlint/blob/HEAD/docs/migrations/v14-to-v15.md) uses Node glob syntax and adds rules. The existing recursive pattern and JSON configuration work unchanged.
- [command-stream 3](https://github.com/link-foundation/command-stream/releases/tag/js-v3.0.0) makes PTY rendering peers optional. These scripts use the shell tag and captured stdout. [Version 4](https://github.com/link-foundation/command-stream/releases/tag/js-v4.0.0) handles cross-spawn 8 itself. Remove the global 7.x override. Browser Commander retains its declared 3.x API and safe cross-spawn 7.1.2.
- [node-gyp 13](https://github.com/nodejs/node-gyp/releases/tag/v13.0.0) raises the Node floor. The example requires 26.15.1. [Peggy 5.1.1](https://github.com/peggyjs/peggy/releases/tag/v5.1.1) uses [from-mem 4](https://github.com/peggyjs/from-mem/releases/tag/v4.0.0) with a Node 22 floor and a compatible semver range. These packages have no direct API calls in the template.
- [Cryptography 51](https://cryptography.io/en/latest/changelog/) is resolved through Python tooling. The template has no direct cryptography API calls. The Rust scripts already build with walkdir 3 through Cargo. Correcting the standalone metadata removes their stale 2.x declaration.

## Upstream reports

These reports contain the corresponding reproductions and proposals. Existing identical reports are linked to keep evidence together.

| Component | Reproduction, local choice and proposed upstream change |
|---|---|
| [Electron Rebuild #1339](https://github.com/electron/rebuild/issues/1339) | Install 4.2.1 then run npm ls node-gyp tar. Keep the override scoped to Rebuild until it ships [node-gyp 13](https://github.com/electron/rebuild/pull/1345). |
| [meta-language #230](https://github.com/link-foundation/meta-language/issues/230#issuecomment-8101495128) and [from-mem #34](https://github.com/peggyjs/from-mem/issues/34) | Install meta-language 0.46.0 and run npm ls peggy semver. Select Peggy 5.1.1 until the upstream JS manifest reaches npm. |
| [PHP-CS-Fixer #10002](https://github.com/PHP-CS-Fixer/PHP-CS-Fixer/issues/10002) | Running composer lint under PHP 8.6 with 3.95.33 exits 1 before linting. Run lint under the supported 8.5 patch until the upstream parser migration lands. |
| [Linux installer #229](https://github.com/electron-userland/electron-installer-common/pull/229#issuecomment-6866781966), [Windows installer #614](https://github.com/electron/windows-installer/pull/614#issuecomment-6866781390), [temp #100](https://github.com/bruce/node-temp/issues/100#issuecomment-8155237352) | npm ci in the example exposes glob 7, inflight and rimraf 2 deprecation warnings. These packages were already locked. The old temporary glob override breaks promisify(require('glob')) in electron-installer-common 0.10.4. Use the native callback APIs below until compatible upstream releases are published. Retain the tested os.arch() correction for electron-winstaller 5.4.4. |
| [TestFX #7465](https://github.com/microsoft/testfx/issues/7465#issuecomment-6866782458) | Microsoft.Testing.Extensions.Telemetry 2.5.3 calls a TrackEvent overload removed in ApplicationInsights 3. Keep 2.23.0 until the compiled consumer migrates. |
| [actionlint #657](https://github.com/rhysd/actionlint/issues/657) and [#682](https://github.com/rhysd/actionlint/issues/682) | Version 1.7.12 lacks queue and Ubuntu 26.04 support. Keep the targeted configuration and policy tests until upstream adds those schema entries. |
| [setup-bun #197](https://github.com/oven-sh/setup-bun/issues/197) | Keep the verified retry for a failed release download until the action offers bounded retries for pinned versions. |
| [Changesets #1139](https://github.com/changesets/changesets/issues/1139#issuecomment-6866780872) | Keep release-time npm lock synchronization for package version changes. The proposed native refresh should update root metadata as well. |

## Rust release timestamps

[Run 52732488857](https://github.com/link-foundation/php-ai-driven-development-pipeline-template/actions/runs/52732488857) passed, but both Cargo audits (log lines 3526 and 3552) reported [RUSTSEC-2026-0543](https://rustsec.org/advisories/RUSTSEC-2026-0543) on chrono 0.4.46. No patched release was available. Reproduce with cargo audit on either lock at 3e52a86. The scripts only format UTC timestamps, so [Jiff Timestamp](https://docs.rs/jiff/1.1.1/jiff/struct.Timestamp.html) with the std feature suffices without a system timezone database. The new tests cover UTC rollover and zero padding in release headings and fragment filenames. Both release writers now use one date formatter.

## Electron installer deprecations

At 513de4d, npm ci emitted five warnings (lines 219–223 of [run 52733724611](https://github.com/link-foundation/php-ai-driven-development-pipeline-template/actions/runs/52733724611)). The lockfile regression test fails on that revision with three glob 7 entries, inflight 1 and rimraf 2. Modern glob exports an object and fails when passed to promisify. The new resolution preserves the Forge DEB, RPM, ZIP and Squirrel makers.

- [ASAR 4](https://github.com/electron/asar/releases/tag/v4.0.0) requires Node 22.12 or later and uses ESM named exports. Both installers use extractFile, available via require on Node 26.15.1. Resolve the old 3.x requests to 4.3.4 as suggested in [Windows installer #611](https://github.com/electron/windows-installer/issues/611).
- For electron-installer-common 0.10.4 only, template-installer-glob 1.0.0 exports Node's callback-based fs.glob for application and package discovery.
- For temp 0.9.4 only, template-temp-rimraf 1.0.0 passes literal paths to fs.rm and fs.rmSync and maps maxBusyTries to maxRetries. This follows the [gh-manager precedent](https://github.com/link-foundation/gh-manager/pull/74). Remove each override when the corresponding parent migrates. Both private packages are local, dependency-free and covered by Dependabot. Neither has a registry release.
- From the JS template run npm ci --prefix examples/universal-app, npm ls --all --prefix examples/universal-app, npm audit --prefix examples/universal-app and node --test --test-timeout=30000 examples/universal-app/scripts/installers.test.cjs. The four tests check the lock, bundled ASAR metadata, moving DEB and RPM files, and synchronous and asynchronous cleanup of bracketed names without deleting a sibling.
