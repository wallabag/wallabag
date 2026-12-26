---
title: Parameters
weight: 7
---

## Environment-first configuration

wallabag is configured with environment variables. The committed `.env` file
holds the default values for production. Only `APP_SECRET` has no default
value.

- For production, export the variables through your web server, PHP-FPM pool,
  systemd unit, or container runtime. If you can't, copy `.env.prod.example`
  to `.env.local` and set your values, starting with `APP_SECRET`. Real
  environment variables always take precedence over `.env.local`.
- For local development, copy `.env.dev.example` to `.env.local`. It sets
  `APP_ENV=dev`. `make dev-setup` does it for you.
- For tests, put overrides in `.env.test.local`.
- For Docker-based local development, copy `docker/php/env.example` to
  `docker/php/env` for Docker-specific overrides.

Keep `DATABASE_URL` in `.env.local` and `.env.test.local` so development and
test can choose different databases, even when you run wallabag in Docker.

{{< callout type="info" >}}
Fresh installs should not create `app/config/parameters.yml`. Upgraded installs
may keep it temporarily: wallabag still reads that file for backward
compatibility, but booting with it emits a deprecation notice and support will
be removed in wallabag 3.0.
{{< /callout >}}

{{< callout type="info" >}}
After changing configuration in production, clear the cache with
`bin/console cache:clear --env=prod`.
{{< /callout >}}

## Symfony runtime variables

| Name | Description | Default |
| -----|-------------|---------|
| APP_ENV | Symfony environment | `prod` |
| APP_DEBUG | Symfony debug flag | `1` in dev, `0` in prod |
| APP_SECRET | Secret used for security-related operations | none, required |

## Application variables

| Name | Description | Default |
| -----|-------------|---------|
| DEFAULT_LOCALE | Default language of your wallabag instance | `en` |
| WALLABAG_BASE_URL | Full URL of your wallabag instance without a trailing slash | `http://127.0.0.1:8000` |
| WALLABAG_REGISTRATION_ENABLED | Enable public registration | `0` |
| WALLABAG_CAPTCHA_ENABLED | Require an image CAPTCHA for HTML user creation | `0` |
| WALLABAG_CONFIRMATION_ENABLED | Send a confirmation email for each registration | `1` |
| WALLABAG_COMPROMISED_PASSWORD_CHECK_ENABLED | Enable compromised-password checks on user forms | `0` |
| WALLABAG_FROM_EMAIL | Address used in the `From:` field for application emails | `wallabag@example.com` |
| WALLABAG_SERVER_NAME | User-friendly name of your instance for 2FA issuer strings | `Your wallabag instance` |
| WALLABAG_TWOFACTOR_SENDER | Sender address for emailed 2FA codes | `no-reply@wallabag.org` |
| WALLABAG_LOG_LEVEL | Minimum level written by the nested production log handler | `error` |
| WALLABAG_USER_AGENT | Default User-Agent used when wallabag fetches content | `Mozilla/5.0 (Windows NT 6.1; WOW64) AppleWebKit/535.2 (KHTML, like Gecko) Chrome/15.0.874.92 Safari/535.2` |
| WALLABAG_SESSION_COOKIE_NAME | Name of the session cookie. Change it if several services share the same host and log each other out | `PHPSESSID` |
| WALLABAG_REMEMBER_ME_COOKIE_NAME | Name of the "remember me" cookie | `REMEMBERME` |
| WALLABAG_TRUSTED_DEVICE_COOKIE_NAME | Name of the two-factor trusted device cookie | `wllbg_trusted_computer` |
| WALLABAG_FETCH_BLOCKED_HOSTS | Optional comma-separated hostname deny-list for outgoing fetches | empty |
| WALLABAG_REMOTE_USER_HEADER | Request header in which a [trusted reverse proxy](#sign-in-through-a-trusted-reverse-proxy) sends the username of the signed-in user. Empty disables it | empty |
| WALLABAG_REMOTE_USER_TRUSTED_PROXIES | Comma-separated IP addresses or CIDR ranges allowed to send that header | empty |
| WALLABAG_UPDATE_CHECK | Check once a day on wallabag.org if a new version is available, and show it to the admins | `1` |
| WALLABAG_OAUTH_ACCESS_TOKEN_LIFETIME | OAuth access-token lifetime in seconds | `3600` |
| WALLABAG_OAUTH_REFRESH_TOKEN_LIFETIME | OAuth refresh-token lifetime in seconds | `1209600` |
| WALLABAG_TABLE_PREFIX | Prefix added to wallabag database tables | `wallabag_` |
| WALLABAG_SITE_CONFIG_FOLDERS | Optional comma-separated list of extra graby site-config folders | empty |
| WALLABAG_ARTICLE_REPORTING_URL | Destination used to report display problems with an article | `mailto:siteconfig@wallabag.org?subject=Wrong%20display%20in%20wallabag` |
| WALLABAG_MAIL_IMPORT_ADDRESS | Address of the mailbox used to [save articles by email]({{< relref "mail_import.md" >}}) | empty |
| WALLABAG_MAIL_IMPORT_DSN | IMAP connection to this mailbox, like `imaps://user:password@imap.example.org:993/INBOX` | empty |
| WALLABAG_MAIL_IMPORT_MAX_LINKS | Maximum number of links saved from a single email | `10` |
| WALLABAG_DISABLED_IMPORTERS | Comma-separated list of importers to remove from the web interface (their pages return a 404) and from the `wallabag:import` command. Their queues and workers are kept, so that pending imports can still be processed. The cache must be cleared after a change. Use their aliases (`readability`, `instapaper`, `pinboard`, `delicious`, `omnivore`, `wallabag_v1`, `wallabag_v2`, `elcurator`, `firefox`, `chrome`, `shaarli`, `pocket_html`, `pocket_csv`, `url_list`) | empty |
| SENTRY_DSN | Optional Sentry DSN used to report application errors | empty |

### Compromised-password protection

Compromised-password checks are disabled by default. Set
`WALLABAG_COMPROMISED_PASSWORD_CHECK_ENABLED=1` to enable checks against
[Have I Been Pwned](https://haveibeenpwned.com/). Only a prefix of the password
hash is sent. Temporary service failures do not block validation.

The check covers public registration, administrator and API user creation,
password changes, and password resets through forms. The installation command
and the `fos:user:create` and `fos:user:change-password` console commands are
not covered.

Clear the production cache after changing this setting if needed.

### CAPTCHA protection for user creation

Set `WALLABAG_CAPTCHA_ENABLED=1` to require a CAPTCHA on public registration
and administrator user-creation forms. The default value, `0`, leaves both
forms unchanged. Clear the production cache after changing the value:

```console
bin/console cache:clear --env=prod
```

Each challenge is stored in the visitor's session. Loading a new image or
submitting the form invalidates the previous answer, including after an
incorrect submission. The challenge has no clock-based expiry; its lifetime is
defined by those refresh and submission events.

The CAPTCHA is image-only and has no audio alternative. For users who cannot
complete it, an administrator should create the account through the protected
administrator form. API user registration remains CAPTCHA-free and is outside
this feature's scope.

A CAPTCHA is only one abuse-prevention layer. It does not replace rate limits,
reverse-proxy controls, or a web application firewall.

### Production log verbosity

`WALLABAG_LOG_LEVEL` controls the minimum level written by the nested Monolog
handler in production. Monolog accepts `debug`, `info`, `notice`, `warning`,
`error`, `critical`, `alert`, and `emergency`.

The main `fingers_crossed` handler continues to activate only at `error`.
Lowering `WALLABAG_LOG_LEVEL` therefore adds buffered context when a request
ends in an error without logging successful requests. For example:

```dotenv
WALLABAG_LOG_LEVEL=debug
```

After changing the value, clear the production cache:

```console
bin/console cache:clear --env=prod
```

### Outgoing fetch hostname deny-list

Set `WALLABAG_FETCH_BLOCKED_HOSTS` to prevent wallabag fetch clients from
requesting selected hostnames. Separate multiple rules with commas:

```dotenv
WALLABAG_FETCH_BLOCKED_HOSTS=example.com,.internal.example,192.0.2.1,2001:db8::1
```

A rule without a leading dot matches only that exact hostname. A rule with one
leading dot matches both the named hostname and all descendants.

| Rule | Blocked examples | Not blocked examples |
| ---- | ---------------- | -------------------- |
| `example.com` | `example.com` | `www.example.com` |
| `.example.com` | `example.com`, `www.example.com`, `deep.api.example.com` | `badexample.com` |
| `my.example.com` | `my.example.com` | `api.my.example.com` |
| `.my.example.com` | `my.example.com`, `api.my.example.com` | `example.com`, `your.example.com` |

Rules are trimmed, lowercased, stripped of a terminal DNS dot, and converted
from internationalized names to UTS46 ASCII form. A port in a requested URL is
ignored while matching, but configuration rules must not contain ports. IPv4
and IPv6 literals are supported as exact rules only; leading-dot IP rules are
invalid.

wallabag checks the initial destination and every HTTP redirect before sending
the next request. Invalid configuration prevents the fetch clients from being
created. Schemes, paths, user information, wildcards, regular expressions,
malformed hostnames, and more than one leading dot are not accepted. After
changing the value in production, run `bin/console cache:clear --env=prod`.

This setting is an operator-managed hostname deny-list, not complete SSRF
protection. It does not resolve DNS names or classify public and private address
ranges. Use network-level egress controls when requests must be isolated from
internal services.

### Sign-in through a trusted reverse proxy

If wallabag runs behind a reverse proxy that already signs users in (an OpenID
Connect, SAML or LDAP authentication middleware, Authelia, Authentik, oauth2-proxy,
etc.), wallabag can trust the proxy instead of showing its own login form.

```dotenv
WALLABAG_REMOTE_USER_HEADER=X-Remote-User
WALLABAG_REMOTE_USER_TRUSTED_PROXIES=10.0.0.5,fd00::/64
```

On each web request from one of the trusted addresses that carries the header,
wallabag signs in the existing account whose username is the header value.
Email addresses are not matched, so configure the proxy to send the wallabag
username.

The proxy verifies the identity, but wallabag picks the account only by its
username. Create the accounts used for this sign-in yourself, with the usernames
the proxy sends, and keep public registration disabled
(`WALLABAG_REGISTRATION_ENABLED=0`). Otherwise someone could register the
username of another person before their account exists.

- Accounts are never created: an unknown or disabled account gets the usual
  login form, and password sign-in keeps working.
- The two-factor challenge is skipped for these sign-ins. Enforce two-factor
  authentication in the proxy instead.
- When the proxy sends another user, the session switches to that user. When it
  stops sending the header, a session it opened ends. Sessions opened with a
  password are not affected, and repeated requests for the signed-in user keep
  the existing session without a new login.
- `Log out` ends the wallabag session only: the next request is signed in again
  while the proxy still sends the header. Use the proxy's own logout.
- The API and the OAuth token endpoint ignore the header without looking up an
  account. They, the feeds (`/feed`), the OPDS catalog (`/opds`) and public share
  links (`/share`) work without a web session, so keep them out of the proxy's
  authentication when mobile apps, browser extensions, feed readers or
  e-readers must reach them.

{{< callout type="warning" >}}
Anyone who can set this header on a request that reaches wallabag from a trusted
address can sign in as any user. The proxy must authenticate every request it
forwards with the header, and must remove or overwrite a header with that name
sent by the client, including on paths it does not authenticate. List only the
proxy's own addresses in `WALLABAG_REMOTE_USER_TRUSTED_PROXIES`, as wallabag
sees them: the address of the connection, not `X-Forwarded-For`. Without a
trusted address, the header is ignored.
{{< /callout >}}

After changing these values in production, run
`bin/console cache:clear --env=prod`.

## Service variables

| Name | Description | Default |
| -----|-------------|---------|
| DATABASE_URL | Doctrine connection string for SQLite, MySQL/MariaDB, or PostgreSQL | `sqlite:///%kernel.project_dir%/data/db/wallabag.sqlite` |
| MAILER_DSN | Symfony Mailer DSN | `smtp://127.0.0.1` |
| REDIS_URL | Redis connection string used by the async import worker | `redis://127.0.0.1:6379` |
| RABBITMQ_URL | RabbitMQ connection string used by the async import worker | `amqp://guest:guest@127.0.0.1:5672` |
| WALLABAG_RABBITMQ_PREFETCH_COUNT | RabbitMQ consumer prefetch value | `10` |

## Redis password

If your Redis password contains characters that need URL encoding, pass it in
the `password` query parameter of `REDIS_URL`. Predis decodes this parameter,
but not an encoded password in `redis://:password@host`. For example, the
password `p@ss:word+&%` can be configured as:

```dotenv
REDIS_URL="redis://localhost:6379/0?password=p%40ss%3Aword%2B%26%25"
```

`REDIS_URL` only configures the asynchronous imports. For Redis-backed PHP
sessions, use a `tcp://` save path, as in `docker/php/env.example`.

## Article problem-reporting destination

`WALLABAG_ARTICLE_REPORTING_URL` accepts an absolute `https:` URL or a
`mailto:` URI with one recipient. An unset or empty value uses the default
address shown above. Invalid values stop the Symfony container from compiling.

Query names and values in the configured URL must use RFC 3986 percent
encoding. wallabag preserves configured query parameters, including a custom
`subject`, but always replaces `body` with the URL of the article being
reported. Fragments are preserved.

```dotenv
WALLABAG_ARTICLE_REPORTING_URL="https://support.example.com/issues/new?template=article"
WALLABAG_ARTICLE_REPORTING_URL="mailto:support@example.com?subject=Article%20display%20problem"
```

Because the value is validated and stored while building the container, clear
the application cache after changing it.

## Legacy mapping for upgraded installs

If an upgraded installation still has `app/config/parameters.yml`, wallabag maps
the legacy keys below to the new environment-variable interface at boot time,
in the `prod` environment only.
Their values override the `.env` files, but real environment variables still
take precedence.

| Legacy key | Environment variable |
| ---------- | -------------------- |
| `secret` | `APP_SECRET` |
| `locale` | `DEFAULT_LOCALE` |
| `domain_name` | `WALLABAG_BASE_URL` |
| `mailer_dsn` | `MAILER_DSN` |
| `fosuser_registration` | `WALLABAG_REGISTRATION_ENABLED` |
| `fosuser_confirmation` | `WALLABAG_CONFIRMATION_ENABLED` |
| `from_email` | `WALLABAG_FROM_EMAIL` |
| `server_name` | `WALLABAG_SERVER_NAME` |
| `twofactor_sender` | `WALLABAG_TWOFACTOR_SENDER` |
| `rabbitmq_prefetch_count` | `WALLABAG_RABBITMQ_PREFETCH_COUNT` |
| `database_*` | `DATABASE_URL` |
| `redis_*` | `REDIS_URL` |
| `rabbitmq_*` | `RABBITMQ_URL` |
| `sentry_dsn` | `SENTRY_DSN` |
| `wallabag_user_agent` | `WALLABAG_USER_AGENT` |
| `fos_oauth_server_access_token_lifetime` | `WALLABAG_OAUTH_ACCESS_TOKEN_LIFETIME` |
| `fos_oauth_server_refresh_token_lifetime` | `WALLABAG_OAUTH_REFRESH_TOKEN_LIFETIME` |
| `database_table_prefix` | `WALLABAG_TABLE_PREFIX` |
