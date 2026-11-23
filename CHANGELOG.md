# Release Notes for Moneybird

## Unreleased

### Fixed
- The redirect after a connect no longer carries the request's token. After a mailed confirmation
  the token is still valid, so the landing page ran `auth/confirm` a second time.

## 0.2.3

### Security
- In an administration with more than one user, the "Who are you?" picker no longer logs anyone in
  by itself: anyone sharing the administration could pick a colleague and get their account. The
  sign-in now finishes through a link mailed to the picked Moneybird user (`auth/confirm`, new
  template `craft-moneybird/_confirm`), unless the session already is the Craft user linked to that
  Moneybird user. Needs a working Craft mailer.
- A posted picker selection is only accepted when it is one of the administrations/users the
  authorised token can see.
- The "Who are you?" picker no longer pre-selects the first user.

## 0.2.2

### Fixed
- `AuthService::setActiveAdministration()` no longer leaves the user with no active administration
  when asked to activate the one that is already active.

## 0.2.1

### Fixed
- The OAuth flow now logs the user in for `rememberedUserSessionDuration` (falling back to
  `userSessionDuration`) instead of the current PHP session only, so an identity cookie is
  issued and returning users are no longer sent through Moneybird's login screen every session.

## Unreleased

### Added
- Moneybird OAuth 2.0 login flow (connect, callback, administration/user pickers, disconnect).
- Encrypted storage of access and refresh tokens, with automatic refresh on expiry.
- `AuthService`, `ApiClient`, `ContactsService` and `DocumentsService`.
- Typed models: `Administration`, `Contact`, `Identity`, `MoneybirdUser`, `Receipt`, `ReceiptLine`.
- `OAuthConnected` and `ReceiptCreated` events.
- `?redirect=` parameter on the connect action to control the post-flow landing URL.
- Plugin settings screen for OAuth credentials (referenced from environment variables).
- Multiple administrations per Craft user: one token row per administration, with
  `AuthService::getConnectedAdministrations()` / `setActiveAdministration()` to switch the active one.
