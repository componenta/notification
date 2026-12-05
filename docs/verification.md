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
