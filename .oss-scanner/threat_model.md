# Threat model: Gatehouse (ernestdefoe/gatehouse)

## What this project does
Gatehouse is a Flarum 2 extension that makes new members wait for approval. The admin keeps three line lists in settings: an allow list of trusted addresses (`ernestdefoe-gatehouse.allow`), a refuse list (`deny`) and reserved usernames (`reserved_usernames`). Patterns are a bare domain (and its subdomains), `@domain` (exact), `.suffix`, a `*`/`?` wildcard over the whole address, or a `/regex/flags` (src/Rules.php). A sign-up from a trusted address activates as normal. Anyone else is put in the `gatehouse_applicants` table as `pending`, gets no activation link, and is locked to a guest's permissions until an admin or a moderator with the `ernestdefoe-gatehouse.decide` permission approves or declines them. An optional sign-up question is stored as the applicant's `reason`.

The extension is an access gate. Any way to become a full member without being approved, while the gate is on, is the core risk.

## Where untrusted input enters
- Sign-up (`POST /api/users` through core, or core's OAuth registration flow): the email, username and `gatehouseReason` (src/Api/UserResourceFields.php, write-once on create, max 1000 chars). src/Listener/RefuseSignUp.php runs on `Saving` and refuses refused addresses, reserved usernames (also on renames) and a missing required answer; admins skip it. src/Listener/HoldNewMember.php runs on `Registered` and holds the member if `Rules::holds()` says so. src/ActivationMailer.php replaces core's `AccountActivationMailer` so a held member gets no activation link until approval (src/Mailer.php `approved()` sends it then).
- Email changes: src/Listener/HoldOnEmailChange.php puts a never-confirmed, never-decided member in the queue when they ask to move to an address the allow list would hold. This closes "sign up with a trusted address you don't own, then switch to your own before confirming". Members who already confirmed an address are not affected, by design.
- Sign-in: src/BlockSignIn.php is a password checker that refuses pending and declined applicants, but only after the password is correct, so it does not reveal who applied.
- Everything else a held member does: src/Access/LockOutApplicants.php replaces their permission groups with `[Guest]` while their status is `pending` or `declined`. This is the real lock. Confirming an email, a resent confirmation link, an OAuth provider that marks the email confirmed, or a session cookie must not get past it. Status is cached for 24 hours per user in src/Standing.php and cleared by `Standing::changed()`; a path that changes status without clearing the cache is a finding.
- The queue: JSON:API resource `gatehouse-applicants` (src/Api/Resource/ApplicantResource.php): `GET /api/gatehouse-applicants` (needs the decide permission; rows scoped by src/Access/ScopeApplicantVisibility.php) and `PATCH /api/gatehouse-applicants/{id}` with `status` approved or declined (src/Access/ApplicantPolicy.php: decide permission, only locked-out applicants, only admins may decide on an admin). Email and reason are hidden from non-admins once an applicant is approved.
- Forum payload (src/Api/ForumResourceFields.php): the actor's own `gatehouseStatus`, `gatehousePending` (deciders only), the question text.
- Notifications and mail: src/Notification/ApplicantBlueprint.php sends deciders the applicant's name, email and reason by alert and email (views/emails/html/applicant.blade.php escapes with `{{ }}`). The admin's custom held and declined messages go to applicants.
- Optional integration: other extensions (Trust Levels) can send a member back to the queue through the public `HoldNewMember::hold()`; an `Approved` event is dispatched for listeners.

## Trust boundaries
- Guest → applicant (signed in, guest permissions) → member → moderator with decide permission → administrator.
- An applicant is untrusted and must have exactly a guest's abilities. Anything core lets every signed-in user do regardless of groups (own profile, avatar, preferences, notifications) is within reach and worth checking for impact.
- A decider sees applicants' emails and answers and can approve or decline waiting or declined accounts, never existing members or admins.
- Administrators are fully trusted, including the allow and refuse patterns they write. An admin creating a user through the API is never held (`Rules::holds()` returns false for an admin actor).
- OAuth providers are trusted for the email they assert, as in core. A provider that lets users claim an unverified allow-listed address is an upstream issue, but Gatehouse treating such a claim differently from a confirmed one is in scope.

## Components that matter most / least
- Most: src/Access/LockOutApplicants.php and src/Standing.php (the lock and its cache); src/Rules.php `holds()` and `matches()` (pattern matching, look-alike domains, case and Unicode handling, `@` parsing); src/Listener/HoldNewMember.php, HoldOnEmailChange.php, RefuseSignUp.php; src/ActivationMailer.php; src/Api/Resource/ApplicantResource.php and src/Access/ApplicantPolicy.php.
- Less: src/PendingCount.php, the sidebar count, email wording, the old-namespace compatibility listener.
- Out of scope: bugs in Flarum core's registration, OAuth or email confirmation flows themselves (report upstream), third-party OAuth providers, and anything needing shell access.

## How to exercise it
- `ext-test` runs the integration suite (tests/integration, PHPUnit) offline on SQLite. There is no unit suite. tests/integration/api/GatehouseTest.php covers holding, look-alike domains, refusals, reserved names, the question, email changes and deciding; AntiSpamTest.php covers fof/anti-spam asking about an account mid-sign-up.
- `forum-start` serves a Flarum 2 forum with Gatehouse enabled at http://127.0.0.1:8080/. Accounts: admin (administrator), mod (Mods group), alice and bob (members), password "password", plus a discussion by alice. Turn the gate on in the admin page (`ernestdefoe-gatehouse.enabled`), set an allow list, then sign up a new account and try to post, reply, like, upload, change email or confirm without approval. Mail goes to the log, so activation and confirmation links can be read there. There is no network, so OAuth providers cannot be used.

## How we rate severity
- Critical: a held or declined applicant gains member permissions (posting, private content, a group) without approval while the gate is on; a guest or member approving applicants or getting admin; reading every applicant's email and answer without the decide permission.
- High: bypassing the allow list (a look-alike or crafted address treated as trusted); getting the activation link or a confirmed, unheld account through an email change, a resend, or OAuth; a decider approving or declining an existing member or admin; stored XSS from an applicant's username or answer in the queue, alert or email that runs for deciders; a stale status cache that leaves a declined applicant unlocked.
- Medium: issues needing an admin or moderator to act on attacker input; signing up with a reserved username through a case, Unicode or rename trick; revealing whether an address applied (account enumeration beyond what core already reveals); CSRF on low-impact actions.
- Low: denial of service needing an admin (for example a slow admin-written regex), hardening with no demonstrated exploit.
- Administrators are fully trusted. Patterns an admin writes, admins creating members directly, and members who joined before the gate was turned on not being held are by design.

## Anything to leave alone
- Existing members who confirmed an address may change it freely; that is documented behavior.
- Core signs a new member in straight after sign-up, so an applicant holding a session is expected. The lock is the permission groups, not the sign-in check.
- A trusted address never being asked the sign-up question is intended.
