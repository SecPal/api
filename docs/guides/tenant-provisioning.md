<!--
SPDX-FileCopyrightText: 2025-2026 SecPal Contributors
SPDX-License-Identifier: CC0-1.0
-->

# Tenant provisioning

A Tenant owns its data and wrapped encryption keys. Global identities acquire
Tenant access through an active membership and the applicable explicit grants.

## Coordinated cutover

The functional Tenant baseline requires PostgreSQL 18 and a clean database.
Existing SecPal pre-1.0 preview databases can be rebuilt as disposable state.
Apply the normal migrations to the clean database, then provision the external
Global Identity root and Tenant KEK through their deployment-owned interfaces.

Production activation and key custody follow the deployment workflow.
[Production boundary](../deployment.md) · [Tenant KEK application interface](../tenant-kek.md)

## Development setup

For a disposable development database with a provisioned synthetic identity root
named `preview` at generation `1`.

```bash
php artisan migrate:fresh
php artisan identity:bootstrap preview 1 --force --no-interaction
php artisan db:seed --no-interaction
```

The development seeder prepares the named development Tenant, wraps its keys,
and loads reference data. The development-only `identity:seed-preview` command
reads the synthetic account password from standard input. Managed previews run
this step during their own setup.

## Provisioning an authorized Tenant

The deployment operator supplies an external approval for the exact Tenant name,
invitation recipient, initial grants, expiry and initiating operator. With the
required key mounts present, the approved operation creates the Tenant with its
wrapped keys and queues a single initial invitation.

```bash
php artisan tenant:provision --approval="$approval_id" --name="$tenant_name"
```

The recipient accepts the invitation using their global account, or registers
through the invitation when eligible. The approved membership and grants define
which Tenant resources they can use. Subsequent administrative grants and
invitations require the applicable delegation rights.

Check Tenant readiness with `php artisan app:validate-setup`. Verify the initial
invitation outcome, active membership and scope through the authenticated API.
The Tenant audit record identifies the provisioning approval and initiating
operator. The deployment workflow owns recovery inputs and ongoing key custody.
[Production boundary](../deployment.md) · [Tenant recovery inputs](https://github.com/SecPal/deployment/blob/main/docs/architecture/production-state.md#recovery-inputs-for-the-portable-layout)
