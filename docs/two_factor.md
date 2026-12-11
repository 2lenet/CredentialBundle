# Two-factor authentication

The bundle does not implement two-factor authentication, but it works with
[`scheb/2fa-bundle`](https://github.com/scheb/2fa) (suggested in `composer.json`).

## What the bundle does

While a user has logged in but not yet passed the second factor, `scheb/2fa-bundle` replaces their token with a
`TwoFactorTokenInterface` token. `CredentialVoter` **denies every right** it manages for such a token, so a pending
session cannot use the rights of the matrix (nor the roles opening the admin page and its actions, when they are
defined in the matrix).

## What the bundle does not do

The voter only reacts to a *pending* second factor. It does **not** force anyone to enrol:

- if the application enables two-factor authentication but a given user has not set it up, no second factor is
  requested, the token is a regular one, and the voter grants that user's rights as usual;
- the bundle cannot tell "two-factor is not set up for this user" from "two-factor is not used by this application".

Requiring a second factor for everyone, or for some users only, is the job of the host application, for instance:

- the `access_control` rules of the firewall (the `IS_AUTHENTICATED_2FA_IN_PROGRESS` attribute of
  `scheb/2fa-bundle` identifies a pending session), to keep the sensitive paths unreachable before the second factor;
- a rule of your own refusing (or redirecting to the enrolment page) the users of a sensitive group who have no
  second factor configured.

## Recommendation

Apply this to the accounts that can change rights: the holders of `ROLE_SUPER_ADMIN` and of the roles listed in
[`protected_roles`](delegation.md), since they can give any role to any group.
