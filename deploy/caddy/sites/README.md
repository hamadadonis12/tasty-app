# Other sites on this server

Caddy loads every `*.caddy` file in this folder as extra sites
(`import /etc/caddy/conf.d/sites/*.caddy` at the end of `deploy/Caddyfile`).
Use it for anything that is not TastyLife but shares the server's ports 80
and 443: the team's tracker, another app, a staging stack running beside
production.

The `.caddy` files are server-only and git-ignored, so a release from the
repository keeps them. One site per file, written exactly as it would be in a
Caddyfile, for example:

```caddy
tracker.example.com {
	reverse_proxy tastylife-tracker:3000
}
```

After adding or changing one: `deploy/tl exec caddy caddy reload --config /etc/caddy/Caddyfile`.
