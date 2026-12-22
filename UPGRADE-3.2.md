# Upgrade from 3.1 to 3.2

CredentialBundle 3.2 hardens the security of the bundle (security audit, 2le/crudit#705).
Most changes need nothing from your application, but some of them can break a page, a link, a subclass or a test,
and one of them changes **who can do what** on the rights page.
Read the [checklist](#checklist) first, then the [behavior changes](#behavior-changes-without-action) to know what your users will notice.

The commands below are run from the root of your project.

## Checklist

### 1. Decide who may grant the roles managing the rights

The roles giving access to the rights page and to its actions are now **protected**: only `ROLE_SUPER_ADMIN` can grant or revoke
them from the page, even someone who holds them. By default:

```yaml
# config/packages/lle_credential.yaml
lle_credential:
    protected_roles:
        - ROLE_ADMIN_DROITS
        - 'ROLE_CREDENTIAL_ACTION_*'
```

If the administrators of your project grant these roles from the page today, either give them `ROLE_SUPER_ADMIN`, or change the list.
`protected_roles: []` turns the protection off. Loading the rights from the remote repository (`lle:credential:load`, the
*Update* button) is not affected.

```bash
grep -rn "protected_roles" config/
```

See [Who can change what](docs/delegation.md).

### 2. Define the `requiredRole` of your groups

A user can only manage the groups whose `requiredRole` they hold, and the page only lists those groups.
A group **without** `requiredRole` stays manageable by every user of the page: define it on every group that must be restricted.

### 3. Adapt what calls the routes of the page

The routes that change the rights (`admin_credential_toggle_group`, `..._toggle_section`, `..._toggle_credential`,
`..._allow_status`, `..._allow_for_status`) and the route that loads the rights (`admin_credential_load`) now require a **POST** request
with a CSRF token (token id `lle_credential`). A GET answers `405`.

- `framework.csrf_protection` must be enabled, **also in the `test` environment** (`when@test`).
  Do not add `lle_credential` to `stateless_token_ids`: it is a session token.
- The routes now have an explicit name (`admin_credential_*`).
- If you override `@LleCredential/credential/index.html.twig` or its JavaScript, take the new version of both:
  the script reads the URLs (`window.lleCredentialMessages.urls`, generated with `path()`, so your route prefix is respected)
  and the token (`csrfToken`) printed by the template, and sends the token in the `X-CSRF-Token` header.
  The *Update* button is now a POST form with a hidden `_token` field.
- A link written by hand to `admin_credential_load` no longer works: use a POST form with the token.

```bash
grep -rn "admin_credential_\(load\|toggle\|allow\)\|credential/\(load\|toggle\|allow\)" templates/ src/ assets/
grep -rn "csrf_protection\|stateless_token_ids" config/
```

Re-install the assets of the bundle:

```bash
php bin/console assets:install
```

### 4. Check `client_url`

The remote repository must be reached over `https`. A plain `http` url is only accepted for `localhost`, `127.0.0.1`,
an internal single-label host name (for instance a Docker service such as `http://remote-repository`) and the `dev` and `test` environments.
Any other url is refused before the project token is sent. Redirections are never followed (the token must not be replayed to another host).

See [Remote repository integration](docs/remote_repository.md#security).

### 5. Update what extends or instantiates the services of the bundle

| Class | Change |
|---|---|
| `CredentialController`, `CredentialManagerController` | the constructor takes a `GrantPolicy` |
| `LoadCredentialController` | the constructor no longer takes a `TranslatorInterface` |
| `CredentialService` | the constructor takes a `RightsCache` and an optional `LoggerInterface` (new last arguments) |
| `LoadCredentialService` | the constructor takes a `RightsCache` and an optional `LoggerInterface` instead of the cache pool |
| `InitCredentialService`, `WarmupCredentialService` | the constructor takes a `RightsCache` instead of the cache pool |
| `WarmupCredentialService` | the constructor also takes a `CredentialFactory` (new last argument) |
| `CredentialService::toggleGroup()`, `toggleSection()` | new optional argument `?array $only` (restrict the change to these credentials) |
| `CredentialService::checkGroupCredentials()`, `allowStatusGroupCredentials()` | return the changes (`array`) instead of `void` |
| `CredentialServiceTrait::resetCache()` | removed: use `RightsCache::reset()` |
| `LoadCredentialCommand`, `InitProjectCommand`, `SyncGroupsCommand`, `WarmupCredentialCommand` | extend the new `AbstractRemoteCommand`: override `process(OutputInterface $output)` instead of `execute()` |

Autowired projects need nothing. If you subclass one of these, or build them by hand (in your tests for instance), adapt the call.

```bash
grep -rln "Lle\\\\CredentialBundle\\\\\(Controller\|Service\|Command\)" src/ tests/
grep -rn "resetCache" src/ tests/
```

### 6. Dependencies

The bundle now declares every package it uses. If your application does not already have them, `composer update` installs
`symfony/asset`, `symfony/security-csrf`, `symfony/twig-bundle`, `symfony/yaml` and a few contracts. Nothing to do for a standard Symfony application.

### 7. Declare `StatusPropertyInterface` on the entities with status rights

The voter only applies the rights by status to a subject that implements `Lle\CredentialBundle\Contracts\StatusPropertyInterface`.
Before, any object with a `getStatusPropertyValue()` method worked. An entity that has the method without declaring the interface
is now **refused** on the roles restricted by status.

```bash
grep -rln "getStatusPropertyValue" src/ | xargs grep -L "StatusPropertyInterface"
```

## Behavior changes (without action)

- **A revocation is applied at once.** The cache of the voter is now reset after every change made from the page, from the commands and from `load`.
  Before, a right unchecked from the page could stay granted until the cache expired.
- **The page only offers what you can change.** Groups you cannot manage, roles you do not hold and the protected roles are not displayed
  (the sections left empty neither); the server refuses them (`403`). A group is also refused (`404`) when it is inactive or `SUPER_ADMIN`,
  a role when it is not visible, a status when it is unknown.
- **Checking a whole group or a whole section only changes the roles you can grant**, never the others. When that is not everything,
  the remote repository is updated role by role (more calls) instead of with the single bulk call.
- **`load` is validated and atomic.** The response of the remote repository is checked before anything is deleted, the replacement runs
  in a transaction (a failure leaves the matrix untouched), and the number of rights granted and revoked is logged (`warning`).
- **Every change made from the page is logged locally** through the PSR-3 logger of the application (`info`, `Credential rights changed.`:
  actor, ip, group, roles, old and new value). A change saved locally but not sent to the remote repository logs a `warning`.
- **Remote and configuration errors are handled in one place.** In JSON for the script of the page, as a flash message and a redirect
  for the others; the messages written by the remote repository are shortened and stripped of markup.
- **Section names and statuses are encoded** in the urls built by the script. A section name containing `/` still cannot work.

The bundle also documents its [two-factor authentication](docs/two_factor.md) behavior: the voter denies the rights while a second factor is pending,
but it does not force anyone to enrol.

## Remote repository (crudit-studio)

Nothing to do: the requests sent by the bundle are the same as in 3.1.5 (same urls, POST, group name in the query), so every version of crudit-studio that serves 3.1 serves 3.2.

The role-by-role update (see above) sends the status variants (`ROLE_X_DRAFT`) to `toggle-credential`, as the remote repository stores them as roles:
a variant the remote repository does not know yet is answered `404` and reported as not synchronized (nothing is lost locally).
