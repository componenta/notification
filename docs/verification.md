# Initial implementation evidence

Local runtime: PHP 8.4.24 CLI. The standalone contract suite was used in vertical test-first slices. The initial success test failed with the absent API; the implementation then passed. Later red cases reproduced unwanted fallback after acceptance/unknown, late missing-channel errors, unsupported messages, duplicate route/channel identities, lost partial reports, missing group/type metadata, unbounded routes, incomplete delivery identity and missing callback resolver. Each was made green before the next slice. Additional acceptance cases exercise existing guarantees without requiring a redundant implementation change.

The final standalone suite contains 19 named cases. All PHP files were linted locally. Composer, PHPUnit, PHPStan, Infection and coverage extensions were not installed in the isolated runtime, and GitHub could not be reached from its shell. Their checks are configured but are not claimed to have passed. GitHub publication uses a separate authenticated interface; compare remote file blobs against local files. The CI mutation target is 90% and the actual score remains unmeasured.

## Design references

- [PHP Pro](https://github.com/Shelamkoff/skills/blob/f9c794807703759925a0d51da3ddd6a91960a8c8/php-pro/SKILL.md), v1.0.0: property contracts, strict types, failure semantics and test selection.
- [Design Software Interfaces](https://github.com/Shelamkoff/design-software-interfaces/tree/a9d5c9f49cea852ade823f72f14a2dbc9027e817/skills/design-software-interfaces), v1.2.1: observable promises, owner boundaries and acceptance cases.
- [Ecom TDD](https://github.com/Shelamkoff/ecom/blob/a77008a7e90c378c88fd18f63ee3b0f93cdbbdb3/.agents/skills/tdd/SKILL.md); matching upstream [Matt Pocock skills](https://github.com/mattpocock/skills/tree/main/skills/engineering/tdd). The Ecom copy determines the workflow.
- [Ecom PHP Testing](https://github.com/Shelamkoff/ecom/blob/a77008a7e90c378c88fd18f63ee3b0f93cdbbdb3/.agents/skills/php-testing/SKILL.md): public behavior, independent expectations and boundary spies; its separate upstream was not established.
- [Symfony Notifier 8.0](https://github.com/symfony/notifier/blob/8.0/Notifier.php): channel/recipient separation and policy selection; its void submission API does not expose a per-route report.
- [Laravel Notifications 12.x](https://github.com/laravel/framework/blob/12.x/src/Illuminate/Notifications/NotificationSender.php): notification-specific routing, locale and per-channel queued dispatch. Componenta separates asynchronous transport from the synchronous core and does not change global locale.
- Componenta [mail](https://github.com/componenta/mail), [queue](https://github.com/componenta/queue), [idempotency](https://github.com/componenta/idempotency), [scheduler](https://github.com/componenta/scheduler), [i18n](https://github.com/componenta/i18n): integrations remain independent.

## Report integrity follow-up

PHP 8.4.24: 25 standalone cases, zero failures, including a decision-table check of all 625 combinations of four channel outcomes (two groups of two alternatives; five outcomes per channel). The table checks route statuses, group outcomes, provider invocation counts and exception identity. Four new test-first slices exposed the missing group projection and the previously admitted invalid group sequences, route identifiers and report structures. Boundary tests exercise 256 and 257 report routes. All PHP files passed lint. No Composer, PHPStan, PHPUnit, coverage or mutation execution is claimed for this follow-up.

## Interruption and boundary audit

The previous GitHub Actions push run (47514530024, commit d41cba2) succeeded on PHP 8.4 and 8.5, including Composer validation, PHPUnit, PHPStan and coverage. PHP 8.5: 25 tests, 4757 assertions, 99.26% line coverage (134/135). Its manual mutation job was skipped.

This revision: PHP 8.4.24, 33 standalone cases and zero failures, including the 625-case decision table with explicit interruption identity assertions. Test-first regressions distinguish ordinary uncertainty from interruption, require matching dispatch-exception identity and enforce standalone group bounds. Boundary cases exercise preflight failures, mutable extension identifiers, unexpected `Error`, locale and opaque provider-reference limits. Local Composer tools are unavailable; CI is a separate verification step.

## Dispatch allocation review

The dispatcher now prepares a flat list, then creates exactly one route result per planned route. After an unexpected error, it records the remaining routes as unattempted without invoking any further channels. Preflight still finishes before any submission. The 33 contract cases pass against both the corrected pre-optimization implementation and the optimized implementation. All ten isolated, syntax-valid targeted source mutations (interruption constraints, fallback, continuation, identity drift, group limits and locale validation) were detected by the shared contract suite on the optimized code. This is targeted fault injection, not a full Infection MSI measurement.

Reproduce the CPU/allocation benchmark with `php benchmarks/run.php 256 accepted` (or `fallback`, `exhausted`). The fixtures use a no-I/O channel and a fixed prepared plan; each measurement is the median of five warmed samples in a fresh CLI process, with identical work per sample. Peak deltas use PHP's allocator accounting after warm-up, not operating-system RSS. PHP 8.4.24, x86_64, default CLI settings; compare against the immediately preceding corrected implementation. Values are per dispatch, not per route.

| Routes / mode | Before (us) | After (us) | Before peak delta (B) | After peak delta (B) |
| --- | ---: | ---: | ---: | ---: |
| 1 accepted | 4.128 | 3.249 | 3400 | 3184 |
| 16 accepted | 43.794 | 34.991 | 25376 | 21920 |
| 256 accepted | 665.492 | 558.471 | 406624 | 351328 |
| 256 fallback | 430.995 | 441.147 | 249192 | 248976 |
| 256 exhausted | 672.279 | 567.251 | 406624 | 351328 |

Reversed-order fallback controls gave before/after 423.653/432.163 and 424.724/421.454 us. The fallback path is effectively unchanged within observed run-to-run variation; do not claim a speed-up there. No production-provider latency, concurrency or real network throughput was measured. Benchmark figures are indicative, not service-level guarantees.

## Independent report-model and diagnostic audit

The GitHub Actions push run 47516131181 (commit 11c47ef) passed on PHP 8.4 and 8.5. PHP 8.5: 33 PHPUnit cases, 6048 assertions, 100% line coverage (149/149), no PHPStan errors. The manual mutation job was skipped.

This revision adds trace-redaction regressions with `zend.exception_ignore_args=0` and a repeated-dispatch test on the same notifier after an interruption. The first trace cases failed before the production changes and pass afterward. The core masks sensitive arguments using PHP's `SensitiveParameter`; it does not erase their values, sanitize the entire exception chain or control external implementation frames. PHP 8.4.24: 39 standalone contract cases passed, including the original 625 dispatch-outcome combinations; 28 PHP files passed lint.

`php tests/report-model.php` exhaustively enumerates every nonempty partition of up to five routes into ordered groups and every assignment of six observable route symbols (accepted, rejected, unavailable, unknown, interrupted, skipped). The independent grammar generates valid traces; the verifier checks both admission and rejection, exact route and group projections and interruption identity. The extended mode (`--extended`) covers up to six routes. Counts are cross-checked against combinatorial formulas rather than derived from production behavior.

| Bound | Valid reports | Rejected reports | Valid standalone groups | Rejected standalone groups |
| --- | ---: | ---: | ---: | ---: |
| 5 | 10,651 | 125,075 | 238 | 9,092 |
| 6 | 67,923 | 1,560,795 | 492 | 55,494 |

Both modes completed with no mismatches on PHP 8.4.24. Seven isolated syntax-valid fault injections were detected by the independent verifier: continuation after interruption, unattempted independent groups without interruption, skipped fallback after a definite negative, attempt after a skipped route, attempt after unknown acceptance, incorrect group projection and lost interruption identity. These are targeted checks, not an Infection MSI. The bounded model does not exhaust sequences of all 256 routes; actual provider behavior, PHPStan, PHPUnit, coverage and full mutation testing require their respective verification environments. The existing CI check now includes the five-route model.

## Maximum-plan dispatch audit

GitHub Actions run 47518553909 (commit 2cb193a) succeeded on PHP 8.4 and 8.5: 39 PHPUnit cases, 6098 assertions, 100% line coverage (149/149), no PHPStan errors, and the five-route report model passed. The manual Infection job was skipped.

`php tests/dispatch-model.php` verifies 2821 plans (594894 planned routes), including a zero-route plan, every interruption position in a 256-route fallback chain and in 256 independent groups, skipped interruptions, all-accepted/unknown/rejected outcomes and 2048 seeded mixed plans. The independent oracle derives each attempted prefix from the first terminal symbol and truncates only after an actually attempted interruption. The verifier checks the complete preflight before submission, exact submission order and cardinality, the original personalized route and recipient, each report field, group projections and exception identity. Both this model and the extended report model completed on PHP 8.4.24 with a 32 MiB memory limit. Seven isolated syntax-valid fault injections were detected by the new model (fallback after accepted/unknown, continuation after interruption, omitted preflight, changed recipient, missing interruption marker, reversed execution order). These checks are bounded synthetic evidence, not proof for every possible plan or actual provider delivery. No new production defect was found in this pass; production sources are unchanged. Full Infection MSI remains unmeasured.


## Public boundary and substitution audit

GitHub Actions run 47520034604 (commit 8c90bdc) completed successfully on PHP 8.4 and 8.5: 39 PHPUnit cases, 6098 assertions, 100% line coverage (149/149), no PHPStan errors, both independent models passed. Infection was skipped in that run.

This revision adds four shared contract cases, all passed on PHP 8.4.24. They independently check each possible byte at relevant identifier, channel, diagnostic-code, locale and delivery-hash positions; byte-length boundaries for public identity owners, locale, hash and provider reference; validation of third-party notification identities before resolving or submitting any route, including an explicit-plan override; and substitution by computed-property implementations of notification, message and channel interfaces. The alphabet oracle uses explicit ASCII sets, not production regular expressions. The tests observe admission and rejection at public boundaries and compare a computed-property dispatch against an established delivery-ID vector.

Twelve isolated syntax-valid fault injections were run against both the previous 39-case suite and the extended 43-case suite. Ten survived the previous suite, but none survived the extended suite: omitted validation of notification type, delivery type/id, report type/recipient, custom notification id/type at dispatch; widened or altered identifier/channel alphabets; rejecting valid custom notification implementations; and an off-by-one provider-reference length limit. These targeted results are not an Infection MSI. No production source changes were necessary.

The full Infection job remains explicitly opt-in: run the existing workflow manually or include `[mutation]` in the head commit message of a push. Ordinary pushes and pull requests do not start it. The thresholds remain 90% MSI and 90% covered MSI; a successful job or measured score must be established separately.


## Infection and sustained-use audit

GitHub Actions run 47521095718 (commit 736c96a) passed all three jobs. Both PHP versions passed 43 PHPUnit cases with 11601 assertions, 100% line coverage (149/149), both models and PHPStan max. Full Infection on PHP 8.5 generated 225 mutants, killed 205, left 20 covered survivors, reported 100% mutation-code coverage and 91% covered MSI. Both configured 90% gates passed. No mutators were excluded or thresholds lowered.

The 20 escaped mutations were reviewed individually. Four are meaningful coverage gaps: dropping list normalization in `DeliveryGroup`, `DeliveryGroupResult` and `DeliveryReport` for named variadics, and removing the overall report-size guard (the original over-limit case also violated the per-group cap). Two new public-contract cases now detect all four isolated mutants; the unchanged implementation passes 45 standalone cases. Fourteen survivors are behaviorally equivalent within the documented input domain: six alternative duplicate-key encodings (valid string tokens map injectively to PHP array keys), three `true`-to-`false` set entries observed only by `isset`, one `<` instead of `<=` comparison that cannot differ because the interrupted group is necessarily Unknown, and four redundant PCRE `D` flags on `\z`-anchored expressions. The remaining two vary the exception's numeric code; the public contract supplies the exception type, cause and route/report identity rather than assigning meaning to numeric codes. No tests assert incidental values solely to raise MSI.

Sustained-use probe: `php -d memory_limit=32M benchmarks/reuse.php`. On PHP 8.4.24 one notifier and a stable eight-route plan handled 102000 dispatches, including 25500 interrupted dispatches and 433500 channel calls. After 2000 warm-up calls and garbage collection, the next 100000 calls retained 0 additional bytes in PHP's allocator accounting. Peak extra memory was approximately 12 KB. Synthetic 256-route no-I/O medians in the same runtime: 554 us accepted, 443 us fallback, 536 us exhausted. This is bounded allocator and CPU evidence, not an operating-system memory or real-provider performance guarantee.

## Independent full-core review

Baseline: `6aa7d01eaa5e296da6da6ec05c6fba5ece8e4112`, Git tree `9fae8d3e6f2325cbacd745da611c1f3c3ae5d095` (verified against GitHub and the local index). Reviewed the entire `src/` tree, contract documentation, test oracles, benchmarks and Composer/CI configuration. GitHub Actions run 47521559507 completed all three jobs successfully: PHP 8.4 and 8.5 each passed 45 PHPUnit tests, 11608 assertions, 100% line coverage (149/149), both models and PHPStan max. Full Infection generated 225 mutants, killed 209 and left 16 survivors; 100% mutation-code coverage, reported covered MSI 92% (209/225 = 92.89%). Reinspection confirmed the previously identified 14 equivalent mutants and two unspecified numeric exception-code variants. No thresholds or mutator exclusions changed.

New independent mixed-channel model (`composer test:channel-model`, or `php tests/channel-model.php`): 1024 seeded plans with four distinct channel registrations in varying order, including 256-route plans, explicit and resolved routing, numeric-looking and case-sensitive identities, opaque binary references, and all 36 combinations of preflight failure type/position in a 12-route plan. One explicit partial-success/return-type failure control yields 1061 plans and 46884 planned routes in total. The oracle checks preflight coverage before external attempts, actual channel and personalized request identity, exact submission sequence, report identity, binary references, group projections, and exception causes. All passed. Two new shared contract cases exercise actual PHP return-type failures at resolver and channel boundaries, including preservation of a previously accepted receipt and suppression of later attempts. Eight isolated, syntax-valid targeted source changes (incorrect channel selection, ignoring override, skipping compatibility checks, failing to catch `TypeError`, fallback after uncertainty, losing either provider reference, substituting recipient) were each detected by the new model.

A separate local Python `hashlib.sha256` oracle (seed 826041) compared 10110 identity tuples, including 10010 distinct tuples and deliberate repetitions, against actual PHP `Delivery` instances. All hashes and repeated identities matched; no unexpected aliases. This was an additional bounded manual check, not a new CI dependency. The 47-case suite and mixed-channel model also passed with `php -n -d memory_limit=32M` (no php.ini or dynamically configured extensions loaded). Local PHP 8.4.24 final run: all 32 PHP files linted, 47 standalone cases, 1628718 report sequences, 55986 standalone group sequences, 2821 dispatch plans (594894 routes), and the new mixed-channel model passed. The sustained-use probe again retained zero extra PHP-allocator bytes after warmup over 100000 calls (102000 total including warmup; 25500 interrupted, 433500 actual channel calls; peak extra 11624 bytes). Fresh 256-route no-I/O medians: 527.220 us accepted, 411.043 us fallback, 543.902 us exhausted. No change in production code; benchmark variation is not an optimization claim.

No new runtime defect was established within the documented synchronous, trusted-extension contract. Clarified three documentation boundaries: preflight covers planned routes rather than unused registrations; reports contain no message objects or separate destination fields but opaque values can still be sensitive; standalone groups cannot validate a delivery hash against enclosing notification/recipient identity. The core cannot guarantee transport effects, global deduplication, durability, safe retries after uncertain acceptance, application authorization or arbitrary extension correctness. Real provider integration, other operating systems/architectures, and future PHP versions were not qualified. The latest full CI and Infection evidence above applies to the identical production sources in the audited baseline; new tests and documentation require their own CI confirmation.
