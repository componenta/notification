# Observable contract

## Scope and owners

The caller submits one logical notification for one recipient. The application owns authorization, preference and consent decisions, localization, destination lookup, message content and the policy that chooses routes. `RouteResolverInterface` is that boundary; it may consult storage but must not submit messages. An explicit `DeliveryPlan` is a trusted caller override. Do not construct it from untrusted input without authorization.

The notifier owns preflight, ordered attempts, fallback and reports. The channel owns validation of its typed message, transport deadlines, provider protocol and classification of actual submission outcomes. It must not treat a timeout after transmission as definite non-acceptance. The core owns no durable store, retry loop, queue, scheduling, receipt or read tracking. Applications should use Componenta queue, idempotency, scheduler, i18n and mail in separate integrations.

## Identity and ownership

Notification id/type, recipient id and route id are case-sensitive ASCII tokens: 1–128 bytes, starting with an alphanumeric character, followed by alphanumerics, dot, underscore, colon or hyphen. Channel names and diagnostic codes are case-sensitive lowercase ASCII tokens, 1–64 bytes, starting with a letter, followed by lowercase alphanumerics, dot, underscore or hyphen. Locale is an optional hyphen-separated ASCII alphanumeric token, up to 128 bytes; it is not a full BCP 47 validator.

IDs must be stable and scoped by the caller (including tenant where relevant). The delivery ID is lowercase SHA-256 of the NUL-delimited tuple `componenta.notification.v1`, notification type, notification id, recipient id, route id, channel name. It is a correlation key, not deduplication or an authorization credential. Reusing the same key with changed content is the caller's error; the core does not fingerprint payloads. Treat provider references as potentially sensitive opaque values (1–1024 bytes).

Plans, routes, reports and concrete value objects have readonly stored properties. A custom notification or channel message must expose stable values and a stable message snapshot throughout the call. A get-only interface property alone does not enforce immutability. Channel names must stay stable after registration. Channels must not mutate supplied messages or recipients. No PHP serialization or constructor-bypassing hydration contract is promised. Pass objects built through their public constructors and factories. PHP `unserialize()` (even with an `allowed_classes` list) does not establish constructor invariants; never deserialize untrusted data into these objects. Persistence and queue adapters should decode and validate an explicit wire schema and reconstruct the objects through their public APIs.

## Preflight and ordering

- A plan is an ordered list of independent groups; each group is a nonempty ordered list of alternatives. One route id may appear only once across the entire plan. A group and a plan each accept at most 256 routes; an empty plan means no delivery was selected. Multiple routes may share a channel name (e.g. several destinations).
- The registry rejects duplicate names. Before the first external submission, the notifier validates each planned route, including fallback routes, against its registered channel and calls the side-effect-free local `supports()` compatibility check. Invalid identity, duplicate routes, unknown channels and incompatible messages are rejected before submission. A routing or preflight exception propagates with no submissions.
- Each selected route is invoked at most once per call. After `Accepted` or `Unknown`, no more alternatives in that group are attempted. After `Rejected` or `Unavailable` the next alternative is attempted if present. Independent groups proceed in order, even after an expected `Unknown`. No implicit retries or implicit fallback channels. Dispatch bookkeeping is local to each invocation; nested or cooperatively interleaved calls do not share results, interruption state or fallback state. This does not make the supplied resolver, channel or transport safe for overlapping use; callers must coordinate their collaborators when necessary.
- A result contains every planned route in original order, zero-based group index, route ID, channel name, delivery ID and optional submission result. A null result means not attempted; it is not success, rejection or an unknown attempt. A report contains the notification and recipient identity, but no message objects or separate destination fields. Caller-supplied identifiers, diagnostic codes and opaque provider references can still contain sensitive data; this structure is not a redaction guarantee.

| Status | Channel guarantee | Next alternative |
| --- | --- | --- |
| Accepted | Provider confirmed acceptance at its submission boundary; no claim of recipient delivery or reading | No |
| Rejected | Provider definitively did not accept; permanent failure for the submitted request | Yes |
| Unavailable | Definitively not accepted; dependency temporarily unavailable | Yes |
| Unknown | May have been accepted; reconcile before retry or fallback | No |

Unexpected `Throwable` from `ChannelInterface::send()` aborts the entire operation, preserves the cause in `DispatchException`, marks the current route `Unknown` with `channel_exception` and `interrupted: true`, retains prior results and leaves later routes unattempted. This is a conservative classification, not a reason to suppress programming failures. No rollback of an accepted external effect. The exception message is generic; do not expose its previous exception to clients or log sensitive data without redaction.

Core methods and constructors mark message-bearing objects, recipient objects, provider references, configuration and report arguments with PHP `SensitiveParameter`. With `zend.exception_ignore_args=0`, ordinary traces of these core frames expose `SensitiveParameterValue` wrappers instead of raw arguments. This is diagnostic hardening, not a secrecy or memory-erasure guarantee: wrappers retain the original value, scalar identifiers and diagnostic codes can remain visible, and the original exception is deliberately preserved. Custom resolvers and channel implementations must mark sensitive parameters on their own concrete methods; PHP does not inherit this attribute from interface parameters. Sanitize all explicit report/log output and exception chains, and keep `zend.exception_ignore_args=1` in production.

## Group outcomes and report integrity

`DeliveryReport::$routes` is the ordered flat list; `DeliveryReport::$groups` contains one `DeliveryGroupResult` per group in the same order. Each group exposes its zero-based `index`, original `routes` (the same immutable result objects) and `status`:

| Group status | Meaning |
| --- | --- |
| Accepted | One attempted alternative was accepted; later alternatives were not attempted. |
| Unknown | One attempted alternative has an uncertain outcome; later alternatives were not attempted. |
| Exhausted | Every alternative was attempted and definitively did not accept the message. |
| NotAttempted | No alternative in the group was attempted because dispatch was interrupted. |

An empty plan produces empty route and group lists. `DeliveryReport::$interruptedRouteId` is null for a normally completed dispatch (including expected unknown outcomes); otherwise it identifies the single route whose unexpected failure interrupted dispatch. `RouteResult::$interrupted` distinguishes that route from normal uncertainty, including a provider result whose diagnostic code happens to be `channel_exception`. The marker requires an `Unknown` result. `DispatchException::$failedRouteId` must match this report marker. Independent groups may continue after an expected `Unknown`; only an interruption leaves trailing `NotAttempted` groups. An overall success Boolean is deliberately omitted: the application decides whether its required groups succeeded.

The public report constructors reject invalid route-result structures, duplicate route IDs and impossible attempt sequences with `InvalidArgumentException`. The complete report also checks its own identifiers, contiguous group indices and the correspondence of each delivery hash to the notification, recipient and route identities; a standalone group has no enclosing notification or recipient identity and cannot check that correspondence. Reports and standalone group reports are limited to 256 routes. Within a group, definite non-acceptance requires the next planned alternative to be attempted, unless there is no alternative; an accepted or unknown outcome terminates attempts. Entirely unattempted groups may appear only after the group containing the explicitly interrupted route. No route after the interruption may have a submission result. A normal unknown result alone does not permit skipping independent groups. These structural checks do not prove that provider effects occurred or that the caller supplied the complete original plan.

## Acceptance cases

The shared executable contract suite verifies success and references, deterministic identity, independent groups, fallback gating, rejection before effects, duplicate identities, bounded plans, unexpected failures, resolver errors and explicit overrides, empty plans, validation, and named variadic ordering. Spies are limited to the external channel boundary. Real provider behavior requires each adapter's conformance and integration suite.

## Exclusions

No claim of exactly-once delivery, transactional dispatch, delivery/read status, guaranteed deadlines or retry safety across calls. A process may terminate after sending and before reporting. Persist operation state externally and reconcile uncertain results. Batch processing is explicit application iteration over recipients; do not share personalized plans across recipients. No framework service locator, container, global locale, concrete transport or runtime dependency beyond PHP 8.4+. Extension code runs in the same PHP process and is trusted; the core is not a sandbox and cannot prevent a malicious channel or resolver from making external calls or mutating its own state. Provider references are opaque bytes, not necessarily valid UTF-8; do not JSON-encode or log them without an explicit encoding/redaction policy.
