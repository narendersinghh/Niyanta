# AI apps (MCP server)

Niyanta is a remote [MCP](https://modelcontextprotocol.io) server, so people can use it from Claude (claude.ai custom connectors, Claude Desktop, Claude Code), ChatGPT and other MCP clients. An app always acts as the person who connected it, with exactly that person's role, permissions and record-level access.

## Endpoints
| URL | What |
|---|---|
| `POST /mcp` | MCP Streamable HTTP, JSON-RPC 2.0, JSON responses only (no SSE), stateless (no `Mcp-Session-Id`). `GET /mcp` answers 405. |
| `GET /.well-known/oauth-protected-resource` (also `…/mcp`) | RFC 9728 resource metadata |
| `GET /.well-known/oauth-authorization-server` | RFC 8414 server metadata |
| `POST /oauth/register` | RFC 7591 dynamic client registration (public clients; redirect URIs https, or http on localhost / 127.0.0.1) |
| `GET/POST /oauth/authorize` | Consent page (normal Niyanta sign-in), code flow with mandatory PKCE S256, `state` passed through, `iss` returned |
| `POST /oauth/token` | `authorization_code` and `refresh_token` grants |
| `POST /oauth/revoke` | RFC 7009 token revocation |
| `/account/ai-apps` | Each person: server URL, setup steps, personal access tokens, connected apps |
| `/admin/ai-apps` | Super Admin: every token and connected app, with revoke |

Protocol versions `2025-06-18` and `2025-03-26`; methods `initialize`, `ping`, `tools/list`, `tools/call`; notifications and batches are accepted. Requests with an `Origin` header from another site are refused. Unauthenticated requests get `401` with `WWW-Authenticate: Bearer resource_metadata="<site>/.well-known/oauth-protected-resource"`, which starts the OAuth flow in claude.ai and ChatGPT.

## Authentication
- **Personal access tokens** (`nym_…`): created on *My profile › AI apps*, shown once, stored as SHA-256 only, expire after 30/90/365 days or never, at most 10 per person. Sent as `Authorization: Bearer <token>`.
- **OAuth 2.1**: access tokens (`nyma_…`) last 1 hour, refresh tokens (`nymr_…`) 30 days and rotate on every use. Reusing a code or an old refresh token disconnects the whole app (replay protection). Everything is stored hashed.
- **Super Admins only.** Both need an active Super Admin account: tokens of anyone else are refused on every request, the consent page and the token pages refuse other roles, and the `2026_12_18_100000_mcp_admin_only` migration removed the old `mcp.use` permission and revoked other people's tokens and apps.
- **Never sent to AI apps** (`Services/Redact.php`, applied to every tool list and every result): payslips and payroll tools, salary/CTC/pay fields, employee and company bank details (account numbers, IFSC, IBAN, SWIFT, UPI), tax and ID numbers (PAN, Aadhaar, tax id), search hits about pay or bank details, and such numbers written inside notes or terms are masked.

## Tools
- **Read:** every tool of the AI assistant (`Modules\Ai\Services\Tools::forUser`), with the same permission and scoping rules.
- **Read:** also `list_services` (catalogue with default price, status and linked projects). `projects_overview` / `clients_overview` take `page` + `limit` (default 30, max 100) and return `total`, `has_more`; `projects_overview` filters by `service` (id or name) or `no_service`; `search_records` takes `limit` (per type, default 6, max 50) and `page`. Projects carry `id`, `client_id`, `client_company`, `client_contact` and `services`.
- **Write** (only in *Read and write* mode and with the matching permission): `create_task`, `update_task`, `add_task_comment`, `log_time` (own time; the manual-time limit, approval, closed weeks and payroll locks apply), `add_client_note`, `create_project_from_service`, `create_service`, `update_service`, `update_project` (only the given fields; services add / remove / replace), `link_services_bulk` (preview unless `confirm: true`; `notify: false` mutes notifications via `Notify::muted`). They call the same service code as the web app (`TaskWrite`, `ProjectWrite`, `ServiceCatalog`, `TimeService::addManual`, `Journey`), so validation, notifications and audit match the browser. Each write is also audited as `mcp.write` with `source: mcp` and limited per person per hour (Settings › AI apps, default 300). Deleting, payroll, HR records, settings and user management are never offered.
- Results are JSON text with absolute links to the Niyanta pages; failures come back as `isError: true` with a readable message, never a stack trace.

## Settings
*Settings › Users & security › AI apps (MCP)*: `mcp.enabled` (default on) switches the server, OAuth and all tokens off at once; `mcp.mode` is `write` (default) or `read`. The module can also be switched off as a whole.

## Setup (for people)
- **claude.ai / Claude Desktop:** Settings › Connectors › Add custom connector › paste `https://<your-site>/mcp` › Connect › Allow.
- **Claude Code:** `claude mcp add --transport http niyanta https://<your-site>/mcp --header "Authorization: Bearer <token>"`
- **ChatGPT:** Settings › Apps & Connectors › Advanced › Developer mode, then create a connector with the server URL (OAuth).

## Notes
- Install Niyanta at the domain root for OAuth discovery: RFC 8414 clients look for `/.well-known/oauth-authorization-server` at the host root, which a sub-folder install cannot answer.
- `.htaccess` already routes `/.well-known/*` to `index.php` and passes the `Authorization` header through on CGI/FastCGI hosts.
- Tables: `mcp_clients`, `mcp_grants`, `mcp_tokens`; the nightly `mcp.prune` job deletes used or expired codes and tokens and clients nobody authorized.
- Tests: `php tests/run.php Mcp` (needs the disposable test database).
