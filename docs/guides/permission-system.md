<!-- SPDX-FileCopyrightText: 2025-2026 SecPal Contributors -->
<!-- SPDX-License-Identifier: CC0-1.0 -->

# API access and authorization

Use the public OpenAPI specification for request and response details.
[SecPal OpenAPI specification](https://github.com/SecPal/contracts/blob/main/docs/openapi.yaml)

Authenticate using the browser session or bearer token. Select an active
membership for the Tenant in which you intend to work. Tenant-scoped operations
require an effective Access Assignment granting the action for the requested
resource. Check the permission catalog and the authorization tests when adding
an operation. [Authentication boundaries](../api/authentication.md) ·
[Authorization architecture](../rbac-architecture.md) ·
[Permission catalog](../../app/Services/Access/AccessPermissionCatalog.php) ·
[Cutover HTTP tests](../../tests/Feature/FunctionalCutoverTest.php)

The target model follows ADR-014 for Tenant identity and access. ADR-025 governs
employment and related time authorities.
[ADR-014](https://github.com/SecPal/.github/blob/main/docs/adr/20260720-tenant-identity-access-model-adr014.md) ·
[ADR-025](https://github.com/SecPal/.github/blob/main/docs/adr/20261002-employment-time-absence-compensation-adr025.md) ·
[Implementation issue](https://github.com/SecPal/api/issues/1345)
