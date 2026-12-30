# Reproduction and CI evidence

The issue's ten historical Dependabot merges were followed by [the final main run](https://github.com/link-foundation/php-ai-driven-development-pipeline-template/actions/runs/52725451783) at `ede2982`. The [issue comment](https://github.com/link-foundation/php-ai-driven-development-pipeline-template/issues/94#issuecomment-8217643247) lists the successful docs, security, pipeline and NuGet submission checks. Only the template job and the tar updater failed there.

| Run | Lines in downloaded log | Finding and response |
|---|---|---|
| 52725451783 | 4020, 4036–4041, 4094, 4101 | Universal app audit reported tar through Capacitor and node-gyp, 14 low and one high, exit 1. |
| 52725501058 | 987, 1028, 1118 | Dependabot reported dependency_still_vulnerable and required at least 8.2.2. The blanket tar 8.0.2 override kept the vulnerable version. |
| 52729411161 at 85677f1 | 1009, 2634 | Initial PR reproduced 15 vulnerabilities and failed the same audit. |
| 52729411166 at 85677f1 | 894, 1369 | No changelog fragment, causing the aggregate failure also seen on #48 and #72. A patch fragment supplies the release trigger. |
| 52731333267 at 384233d | job 163201361184, 206–207 | zizmor 1.34.0 reported insufficient cooldown on the new Rust entry. Apply seven days as for all existing entries. |

To reproduce, check out `ede2982` in a separate worktree and run `npm audit --prefix docs/case-studies/issue-1/data/templates/js/examples/universal-app`. The untouched graph produced 16 findings locally, including the cross-spawn issue masked by CI's temporary edits. The former workflow deleted npm and Deno locks, patched several pins and rebuilt the graphs before testing. Its audit therefore differed from a clean checkout.

Removing the old overrides alone still resolves tar 7.5.24 through @electron/rebuild 4.2.1 and node-gyp 12.4.0. The scoped node-gyp 13.2.0 resolution brings tar 8.2.3 to both paths. For the other npm project, an unpatched clean resolution exposed semver 7.7.4 through Peggy. A fresh Deno lock seeded from the audited npm lock also removes the vulnerable cached minimatch line.

Run the same audits on the PR and compare with [Captured templates](https://github.com/link-foundation/php-ai-driven-development-pipeline-template/actions/runs/52731333215). All four jobs passed on the first implementation push. WorkflowPolicyTest::testTemplateAuditsUseCommittedDependencyTrees and WorkflowRecoveryTest::testTemplatesUseFrozenLocksOutsideTheReleaseWorkflow guard the installation strategy. The actual npm, Deno, pip, Cargo, NuGet and Composer audits remain mandatory. The PR cannot itself change the historical main runs.
