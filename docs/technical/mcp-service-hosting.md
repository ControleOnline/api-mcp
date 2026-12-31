# api-mcp: hosting contract for mcp.controleonline.com

Source: [api-platform-mcp#277](https://github.com/ControleOnline/api-platform-mcp/issues/277).

`api-mcp` is a fork of `api-community` that serves only the Controle Online MCP, at
`https://mcp.controleonline.com/` ([api-community#1144](https://github.com/ControleOnline/api-community/issues/1144)).
A deploy, restart or outage of the main API must not take the MCP down.

## What runs here

Only the MCP protocol. There are no entities, business services, tenants or database: tools, permissions and data
come from the API over HTTP, with the user's own token.

```
AI client --Bearer token--> mcp (/) --same token--> API: GET /api-catalog, then the operation itself
```

- One tool, `api`, with the actions `search`, `describe`, `read` and `write` (`write` only with the scope `mcp:write`).
  `MCP_SPLIT_WRITE_TOOL=1` moves the writes to a second tool, `api_write`, so clients can approve reads once and still
  confirm each write.
- The catalog has what the user may use, and is kept for 60 seconds per token. The API checks every call.
- The API must list this service in `OAUTH_EXTERNAL_RESOURCES`; it limits these tokens to the catalog, the consented
  scopes and the user's own companies.
- New operations are published in the API, by the module that owns them (`ApiCatalogContributorInterface`). Nothing changes here.

| Path | Why |
| --- | --- |
| `/` | The MCP (GET discovery, POST JSON-RPC) |
| `/.well-known/oauth-protected-resource` | Required by the protocol: tells the client to authenticate at the API |
| `/health` | Monitoring |

Everything else is a 404: no other route exists (`App\Mcp\McpKernel`, covered by `tests/Mcp`).

| Variable | Default |
| --- | --- |
| `MCP_API_URL` | `https://api.controleonline.com` |
| `OAUTH_AUTHORIZATION_SERVER` | `https://api.controleonline.com` |
| `OAUTH_RESOURCE` | `https://mcp.controleonline.com` |
| `MCP_SPLIT_WRITE_TOOL` | `0` |

The database and tenancy variables and the API secrets are not read any more.

## Modules

`controleonline/mcp` (its `src/Gateway`) and `controleonline/healthcheck-sdk`.

## Updating from api-community

Run `bin/update-from-api-community` on a task branch: it merges the current `api-community` master as one
snapshot commit, keeping a common ancestor for the next update. The inherited files are kept as they are and are not loaded.

Files that belong to this fork, the only ones where a conflict is expected: `composer.json`, `public/index.php`,
`bin/console`, `config/mcp/`, `src/Mcp/`, `tests/Mcp/`, `phpunit.mcp.xml.dist`, `bin/update-from-api-community`,
`.github/workflows/{deploy,pull-request-checks}.yml`, `.release/`, `README.md` and this document. Keep ours in all of them.

## Environment

Only production, on shared hosting at Locaweb (its own site, PHP 8.5). A push to `master` runs
`.github/workflows/deploy.yml`: it builds the package (`scripts/package-locaweb.sh`), sends it by SFTP to
`~/releases/<sha>` and replaces `public_html/index.php`, which selects the release. Then it checks the origin.

- Rollback: run the workflow with `release` = the previous sha (the last releases stay on the host).
- No database, no `.env.local` and no secret of the API: the package carries only public defaults.
- Only `public_html` is served. The code stays outside it.
- Plain FTP on this host has no encryption: use SFTP.

## DNS

`mcp` in the Cloudflare zone, proxied, `CNAME` to the site's `websiteseguro.com` name, which has a valid certificate
at the origin (the zone uses SSL `strict`). Cloudflare issues the public certificate.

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

## GitHub secrets (repo api-mcp, environment `production`)

`MCP_FTP_HOST`, `MCP_FTP_USER`, `MCP_FTP_PASSWORD` (TeamPass, item "MCP").
