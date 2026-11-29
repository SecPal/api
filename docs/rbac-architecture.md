<!-- SPDX-FileCopyrightText: 2025-2026 SecPal Contributors -->
<!-- SPDX-License-Identifier: CC0-1.0 -->

# Membership and resource authorization

A User owns a global identity. A Tenant Membership connects that identity to
one Tenant and can link it to an Employee in the same Tenant. The browser session
or bearer credential establishes the active membership for a request. Switching
membership is an authenticated operation. The API resolves the selected
membership again before using it to authorize access.
[Membership context routes](../app/Http/Routes/MembershipContextRoutes.php)

## Permissions and scopes

An Access Assignment grants a permission directly or through a role version.
It binds that authority to specific scopes and an effective interval. The
permission catalog defines which scope types each action accepts. Supported
scopes cover the Tenant, an Establishment, a Customer, a Site, or the membership's
linked Employee. Actions on different resources in a single request still need
their respective permissions.
[Permission catalog](../app/Services/Access/AccessPermissionCatalog.php)

Tenant and resource identifiers describe a target. Derive Tenant authority from
the active membership and constrain lookups and mutations by that Tenant and the
applicable resource scopes. Personnel visibility follows the Employee's
effective Establishment assignment. Self-service requires the designated
permission and an exact match to the membership's linked Employee.
[Employee policy](../app/Policies/EmployeePolicy.php)

Delegated grant actions require an explicit administrative permission and the
applicable delegation ceiling. Grant and revoke operations are coordinated with
membership changes. Resource mutations with revocable rights recheck authority
inside the write transaction.
[Access Assignment service](../app/Services/Access/AccessAssignmentService.php)

## Effective dates and membership lifecycle

An employment period may start with an agreed contractual expiry. This boundary
limits the employment basis of membership and participates in the same
non-overlap and effective-date rules as other periods. A separately approved
end decision records an actual employment end or a correction. A scheduled
expiry alone can end access through the employment basis while preserving the
global identity for the authoritative decision. The lifecycle re-evaluates all
membership bases when considering retirement of a global account.
[Employment service](../app/Services/EmploymentService.php) ·
[Membership service](../app/Services/TenantMembershipService.php)

## Activity and personnel evidence

Activity read and verification use the active membership and the same visibility
rules. Staff activity is scoped using the subject's effective assignment at the
time of the event. The Tenant-level system activity permission is separate.
Activity and Tenant IDs in the Activity HTTP contract are decimal strings so
clients can preserve the full PostgreSQL BIGINT range. The API uses the existing
numeric order for hash chaining, Merkle verification and archival evidence.
[Activity policy](../app/Policies/ActivityPolicy.php) ·
[Activity controller](../app/Http/Controllers/Api/V1/ActivityLogController.php)

Personnel evidence has independent permissions for registration, detail,
download and governing decisions. Approved purpose and privacy decisions bind
an evidence document to a defined use. Downloads apply authorization separately
from metadata reads.
[Personnel evidence routes](../app/Http/Routes/PersonnelEvidenceRoutes.php)

The public operations and schemas are defined by the OpenAPI contract.
[SecPal OpenAPI specification](https://github.com/SecPal/contracts/blob/main/docs/openapi.yaml)
