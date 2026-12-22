# Who can change what

The admin page (`/admin/credential/`) lets a user tick rights for groups. To prevent anyone from giving themselves
more power than they were given, every change is checked on the server, and the page only displays what the user
can actually change:

| Rule | Detail |
|---|---|
| Groups | A group can only be managed by a user holding its `requiredRole` (a group without one is open to every user of the page). Other groups are not listed. |
| Roles | A role can only be granted or revoked by a user who holds it. Other roles are not listed (nor the sections that would be empty). |
| Protected roles | The roles listed in `protected_roles` can only be granted or revoked by `ROLE_SUPER_ADMIN`, even by a user who holds them. They are not listed for anyone else. |
| `ROLE_SUPER_ADMIN` | Manages every group and every role. |
| Whole group / whole section | Ticking a whole group or a whole section only changes the roles the user can grant, never the others. A status variant of a role (`ROLE_X_DRAFT`) follows the role it belongs to. |

The remote repository can only toggle a whole group or section at once. When a user cannot change every role, the
bundle therefore sends one call per role they can change instead (more calls, but the remote repository stays in
sync). `ROLE_SUPER_ADMIN` keeps the single bulk call.

Refused requests answer `403`.

## Protected roles

By default the roles giving access to the page and to its actions are protected:

```yaml
# config/packages/lle_credential.yaml
lle_credential:
    protected_roles:
        - ROLE_ADMIN_DROITS
        - 'ROLE_CREDENTIAL_ACTION_*'
```

Patterns are matched with PHP's `fnmatch()`. The list you give replaces the default one; `protected_roles: []` turns the
protection off.

> **Upgrading**: before this protection, anyone allowed to tick a role could tick `ROLE_ADMIN_DROITS` or
> `ROLE_CREDENTIAL_ACTION_*` too. If administrators of your project grant these roles from the page, they now need
> `ROLE_SUPER_ADMIN`, or you have to change `protected_roles`. Loading the rights from the remote repository
> (`lle:credential:load`, the "Update" button) is not affected.

Define the `requiredRole` of your groups: without it, the group is manageable by every user of the page.
