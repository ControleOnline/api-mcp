# api-mcp: hosting contract for mcp.controleonline.com

Source: [api-platform-mcp#277](https://github.com/ControleOnline/api-platform-mcp/issues/277).

`api-mcp` is a fork of `api-community` that serves only the Controle Online MCP, at
`https://mcp.controleonline.com/` ([api-community#1144](https://github.com/ControleOnline/api-community/issues/1144)).
A deploy, restart or outage of the main API must not take the MCP down.

## Public surface

| Path | Why |
| --- | --- |
| `/` | The MCP (GET discovery, POST JSON-RPC) |
| `/.well-known/oauth-protected-resource` | Required by the protocol: tells the client to authenticate at the API |
| `/health` | Monitoring |

Everything else is a 404 (`App\Mcp\McpOnlySubscriber`, covered by `tests/Mcp`). The API routes stay
registered on purpose: the `api_*` tools call them as sub-requests with the caller's permissions.

## Modules

`controleonline/mcp` uses common, people, users, tasks and integration directly; integration brings
financial, orders, products, accounting, logistic, contract, queue, multi-tenancy, messages-sdk and
whatsapp-sdk (service injection and Doctrine associations), so none of those can be removed. `report` is optional
(two tools: operational insights and attendance). `ead`, `smoke-tests-playground` and `spc-sdk` are out.

## Updating from api-community

Run `bin/update-from-api-community` on a task branch: it merges the current `api-community` master as one
snapshot commit, keeping a common ancestor for the next update. The full history is not here because GitHub blocks
pushing old commits that contain secrets.

Files that belong to this fork, the only ones where a conflict is expected: `composer.json`,
`config/bundles.php`, `config/packages/{doctrine_migrations,zz_vendor_api_platform_paths,zz_vendor_entity_paths,zz_mcp_service}.yaml`,
`src/Mcp/`, `tests/Mcp/`, `bin/update-from-api-community`, `.github/workflows/deploy.yml`, `.release/`, `README.md` and this document. In a
`composer.json` conflict, keep the upstream versions and leave the three removed modules out.

## Environments

| Branch | Host | App dir on vps66769 |
| --- | --- | --- |
| `master` | `mcp.controleonline.com` | `/home/mcp/apps/production` |
| `staging` | `s-mcp.controleonline.com` | `/home/mcp/apps/staging` |
| `dev` | none (QA reviews the PR) | — |

`.github/workflows/deploy.yml` deploys on push to `staging`/`master` (or by
`workflow_dispatch`), then checks `GET /health` three times in a row.

## Host (Locaweb VPS vps66769, same recipe as api-auth)

- Linux user `mcp` with key-only login, group `www-data`; home `/home/mcp` mode `750`.
- php-fpm pool `/etc/php/8.5/fpm/pool.d/mcp.conf`: `user = mcp`, socket
  `/run/php/php8.5-fpm-mcp.sock`, `pm = ondemand`. The pool is separate from api-auth and from
  every other app, so a restart of another pool does not affect the MCP.
- nginx vhost per host, `root /home/mcp/apps/<env>/public`, front controller `index.php` on the
  `mcp` socket, `/.well-known/acme-challenge/` served from `/var/www/html`, TLS by certbot.
  Do **not** serve `/.well-known/oauth-*` from nginx. Symfony answers it.
- SSH to vps66769 is open only from the gateway. The workflow jumps with the password jump user
  (`staging`, TeamPass item 49), because the key-only jump users don't accept passwords.

## DNS

Create `mcp` and `s-mcp` in the Cloudflare zone `controleonline.com` as
`CNAME vps66769.publiccloud.com.br`, **DNS only** (no proxy). Proxying would break the MCP
streaming responses and OAuth. Create the record before running certbot.

## Server-side `.env.local` (not in git)

The deploy fails when `/home/mcp/apps/<env>/.env.local` is missing. Keys:

| Key | Value |
| --- | --- |
| `APP_ENV` | `prod` |
| `APP_SECRET` | **same value as api-community**: the API signs the access tokens (HS256) and this service validates them |
| `OAUTH_AUTHORIZATION_SERVER`, `OAUTH_RESOURCE` | default `https://api.controleonline.com` and `https://mcp.controleonline.com`; staging must set its own pair |
| `TENANCY_LOCALHOST_HOST` | real host of the servers registered as `localhost` (the main API machine) |
| `APP_DOMAIN` | `mcp.controleonline.com` (`s-mcp…` on staging). Fallback issuer only |
| `MULTI_TENANCY` | `1` |
| `TENANCY_SECRET` | same value as api-community, because it decrypts the tenant credentials stored in `servers` |
| `DATABASE_*` | the platform's multi-tenancy registry |
| `APP_TIMEZONE`, `CORS_ALLOW_ORIGIN`, `LOCK_DSN`, `MESSENGER_TRANSPORT_DSN`, `MAILER_DSN` | same meaning as api-community; `LOCK_DSN=flock` is enough on one node |

## Database

The MCP has no registry of its own: it reads the same `tenancies`/`servers` as the API. A row for
`mcp.controleonline.com` (and `s-mcp…`) must point at the server of the tenant it serves. The URL has no tenant
segment, so this host serves only that tenant. No migrations run from this repo.

## Authentication

This service has no login and issues no token. The client reads `/.well-known/oauth-protected-resource`, signs in at
the API (consent on the frontend) and gets a token whose issuer is the API and whose audience is
`https://mcp.controleonline.com`. Any other issuer or audience is refused here, and the API refuses tokens meant for
this service. On the API, `OAUTH_EXTERNAL_RESOURCES=https://mcp.controleonline.com` enables it.

A revoked access token may still be accepted here until it expires (15 minutes at most): the revocation list is a
local cache of the API. Refresh is refused at once.

## Monitoring (C3PO)

After the first green production deploy, add `https://mcp.controleonline.com/health` (expect
200) to the C3PO monitors next to `api.controleonline.com`.

## GitHub secrets (repo api-mcp, environments `staging` and `production`)

`MCP_SSH_HOST` (vps66769), `MCP_SSH_USER` (`mcp`), `MCP_SSH_KEY` (private key for `mcp`, kept in
TeamPass), `JUMP_HOST`, `JUMP_USER`, `JUMP_PASS` (gateway, TeamPass item 49).
