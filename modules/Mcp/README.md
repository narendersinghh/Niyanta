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
- **Who:** everyone with the permission `mcp.use` (all roles by default), limited to their own role(s). Tool lists only hold what those roles allow, every call checks the permissions and the records again, and records a person cannot see do not exist for them. Access is checked on every request, token exchange and consent page.
- **Never sent to AI apps** (`Services/Redact.php`, applied to every tool list and every result): payslips and payroll tools, salary/CTC/pay fields, employee and company bank details (account numbers, IFSC, IBAN, SWIFT, UPI), tax and ID numbers (PAN, Aadhaar, tax id), search hits about pay or bank details, and such numbers written inside notes or terms are masked.

## Tools
- **Read:** every tool of the AI assistant (`Modules\Ai\Services\Tools::forUser`), with the same permission and scoping rules.
- **Read:** also `list_services` (catalogue with status and linked projects; the default price only for people who manage projects) and `upcoming_meetings` (own and invited ones; `all: true` adds those of the person's clients, projects and team with `meetings.use`). `projects_overview` / `clients_overview` take `page` + `limit` (default 30, max 100) and return `total`, `has_more`; `projects_overview` filters by `service` (id or name) or `no_service`; `search_records` takes `limit` (per type, default 6, max 50) and `page`. Projects carry `id`, `client_id`, `client_company`, `client_contact` and `services`.
- **Write** (only in *Read and write* mode and with the matching permission), in `Services/WriteTools.php`, `ActionTools.php` and `MoreTools.php`:
  - Tasks: `create_task`, `update_task` (also milestone, estimate, billable; status todo reopens), `add_subtask`, `add_task_comment`
  - Projects: `create_project`, `create_project_from_service`, `update_project` (only the given fields: client, dates, scope, deliverables, billing, team, services...), `add_to_brief`, `create_milestone`, `update_milestone`, `create_service`, `update_service`, `link_services_bulk`
  - Clients and billing: `create_client`, `update_client`, `add_client_note`, `create_quotation`, `update_quotation`, `send_quotation`, `mark_quotation`, `convert_quotation`, `create_invoice`, `update_invoice`, `send_invoice`, `record_payment`
  - To-dos and routines: `create_todo`, `update_todo`, `complete_todo`, `reopen_todo`, `create_routine`, `pause_routine`
  - Meetings: `add_meeting`, `update_meeting`, `cancel_meeting`, `respond_meeting`, `assign_meeting`
  - Own time and leave: `log_time`, `update_time_entry`, `apply_leave`, `cancel_leave`; HR: `decide_leave`
  - Notes: `create_note` (private to the person), `create_team_note`
- **Two steps:** `send_quotation`, `send_invoice`, `mark_quotation`, `convert_quotation`, `record_payment`, `decide_leave`, `cancel_leave`, `cancel_meeting`, `create_team_note` and `link_services_bulk` only preview until they are called with `confirm: true`.
- Write tools run the service code, or the controller action, of the web app, so validation, permissions, notifications and audit match the browser. Each write is also audited as `mcp.write` with `source: mcp` and limited per person per hour (Settings › AI apps, default 300; previews are free).
- **Never offered:** deleting, payroll, HR records, other people's time or attendance, reading or sharing personal notes, uploads, settings and user management. The timer only runs in the desktop app.
- Goraiya's chat offers the same write tools as cards to confirm (`Modules\Ai\Services\Actions`). A new tool needs an entry there in `AREAS` and `HEAD`, and in `CONFIRM` when it works in two steps. Keys of a result that start with `_` are for the card and the audit and never reach an app.
- Results are JSON text with absolute links to the Niyanta pages; failures come back as `isError: true` with a readable message, never a stack trace.

## Settings
*Settings › AI apps*: `mcp.enabled` (default on) switches the server, OAuth and all tokens off at once; `mcp.mode` is `write` (default) or `read`. The module can also be switched off as a whole.

## Setup (for people)
- **claude.ai / Claude Desktop:** Settings › Connectors › Add custom connector › paste `https://<your-site>/mcp` › Connect › Allow.
- **Claude Code:** `claude mcp add --transport http niyanta https://<your-site>/mcp --header "Authorization: Bearer <token>"`
- **ChatGPT:** Settings › Apps & Connectors › Advanced › Developer mode, then create a connector with the server URL (OAuth).

## Notes
- Install Niyanta at the domain root for OAuth discovery: RFC 8414 clients look for `/.well-known/oauth-authorization-server` at the host root, which a sub-folder install cannot answer.
- `.htaccess` already routes `/.well-known/*` to `index.php` and passes the `Authorization` header through on CGI/FastCGI hosts.
- Tables: `mcp_clients`, `mcp_grants`, `mcp_tokens`; the nightly `mcp.prune` job deletes used or expired codes and tokens and clients nobody authorized.
- Tests: `php tests/run.php Mcp` (needs the disposable test database).
