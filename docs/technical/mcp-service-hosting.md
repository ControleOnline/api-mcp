# api-mcp: hosting contract for mcp.controleonline.com

Source: [api-platform-mcp#277](https://github.com/ControleOnline/api-platform-mcp/issues/277).

`api-mcp` is a fork of `api-community` that serves the Controle Online MCP as a separate
service. A deploy, restart or outage of the main API (`api.controleonline.com`) must not take
the MCP down. The MCP code itself still comes from the `controleonline/mcp` and
`controleonline/users` modules, so both hosts serve the same tools, OAuth and discovery.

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
  Do **not** proxy `/.well-known/oauth-*`. Symfony serves it (see OAuth below).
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
| `APP_SECRET` | own random secret. OAuth codes and access tokens are signed with `kernel.secret`, and the issuer differs anyway, so tokens never cross hosts |
| `APP_DOMAIN` | `mcp.controleonline.com` (`s-mcp…` on staging). Fallback issuer only |
| `MANAGER_APP` | the manager URL that hosts the OAuth consent screen (same as api-community) |
| `MULTI_TENANCY` | `1` |
| `TENANCY_SECRET` | same value as api-community, because it decrypts the tenant credentials stored in `servers` |
| `DATABASE_*` | the MCP's **own** control database (see below) |
| `APP_TIMEZONE`, `CORS_ALLOW_ORIGIN`, `LOCK_DSN`, `MESSENGER_TRANSPORT_DSN`, `MAILER_DSN` | same meaning as api-community; `LOCK_DSN=flock` is enough on one node |

## Database

Kim (23/12): every fork of the service split has its **own database**. For api-mcp that is
the default (control) connection, for example `control2_mcp` on the production MariaDB.
vps66769 (191.252.92.186) is already on the Remote MySQL allow list. It holds the
multi-tenancy registry (`tenancies`, `servers`), with a dedicated MySQL user that is not the
api-community one.

- `tenancies` needs a row for `mcp.controleonline.com` (and `s-mcp…`) pointing at the
  Controle Online tenant. Bare `/mcp`, `/health` and `/.well-known/*` resolve the tenant from the
  request host. An unknown host returns `404 Tenant not found`.
- Tenants reachable through `/mcp/{domain}` need their `app_host` rows copied from the
  api-community registry. A tenant missing from the MCP registry gets a 404 on this host only.
- Tenant data (orders, products, `oauth_refresh_tokens`, …) stays in the tenant databases.
  No migrations run from this repo: the tenant schema belongs to api-community.

## OAuth and discovery

No code change is needed. `OAuthProtectedResource::getIssuer()` (api-platform-users) builds the
issuer from the request host (`DomainService::getMainDomain()`). So on the new host:

- `https://mcp.controleonline.com/.well-known/oauth-authorization-server` → issuer `https://mcp.controleonline.com`
- `https://mcp.controleonline.com/.well-known/oauth-protected-resource/mcp` → resource `https://mcp.controleonline.com/mcp`
- `https://api.controleonline.com/mcp` keeps working unchanged until the connectors migrate.

A connector moves by changing its URL to `https://mcp.controleonline.com/mcp[/<tenant>]` and
signing in again. Tokens issued by one host are rejected by the other because `iss`/`aud`
differ.

## Monitoring (C3PO)

After the first green production deploy, add `https://mcp.controleonline.com/health` (expect
200) to the C3PO monitors next to `api.controleonline.com`.

## GitHub secrets (repo api-mcp, environments `staging` and `production`)

`MCP_SSH_HOST` (vps66769), `MCP_SSH_USER` (`mcp`), `MCP_SSH_KEY` (private key for `mcp`, kept in
TeamPass), `JUMP_HOST`, `JUMP_USER`, `JUMP_PASS` (gateway, TeamPass item 49).
