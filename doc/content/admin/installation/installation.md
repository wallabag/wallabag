---
title: Installation
weight: 2
---

## On a dedicated web server (recommended way)

Install wallabag with [wallabin](https://github.com/wallabag/wallabin), a single
file that only needs PHP. It downloads the latest release, checks its
signature, asks for your configuration, and creates the database and the admin
user:

```bash
curl -L -o wallabin.phar https://wallabag.org/wallabin
php wallabin.phar install /var/www/wallabag
```

{{< callout type="warning" >}}
wallabag 2.7 needs PHP 8.2, 8.3 or 8.4. PHP 8.5 is not supported yet: if it's
the default version of your server, run wallabin with another one, for example
`php8.4 wallabin.phar install`.
{{< /callout >}}

Now, read the next step to create your virtual host, then
access your wallabag.

{{< callout type="info" >}}
wallabag is configured with environment variables. For production, export the
variables through your web server, PHP-FPM, or container runtime, or copy
`.env.prod.example` to `.env.local` and set your values: at least
`APP_SECRET`, a long random string (wallabag doesn't start with an empty one),
`WALLABAG_BASE_URL`, the URL of your instance, and `WALLABAG_FROM_EMAIL`, the
sender of the emails. wallabin creates this `.env.local` file with a random
`APP_SECRET` if it doesn't exist. See
[Parameters]({{< relref "../parameters.md" >}}) for the full list.
{{< /callout >}}

{{< callout type="info" >}}
If you want to use SQLite to store your data, set
`DATABASE_URL=sqlite:///%kernel.project_dir%/data/db/wallabag.sqlite`.
{{< /callout >}}

{{< callout type="info" >}}
If you're installing wallabag behind Squid as a reverse proxy, make sure to update your `squid.conf` configuration to include `login=PASS` in the `cache_peer` line. This is necessary for API calls to work properly.
{{< /callout >}}

## On shared hosting

We provide a package with all dependencies inside. Execute this command to
download and extract the latest package:

```bash
wget https://wllbg.org/latest-v2-package && tar xvf latest-v2-package
```

You will find the [SHA-256 checksum of the latest package on our website](https://wallabag.org/#download).

To upgrade an existing installation, don't follow the steps below: follow the
[upgrade guide for shared hosting]({{< relref "../upgrade/#upgrade-on-a-shared-hosting" >}}).

For a fresh install, the package doesn't contain any database or account. Copy
`.env.prod.example` to `.env.local` and set your values: at least `APP_SECRET`,
a long random string, `WALLABAG_BASE_URL`, `DATABASE_URL` and
`WALLABAG_FROM_EMAIL`. See [Parameters]({{< relref "../parameters.md" >}}) for
the full list.

Then run the installer, only for a fresh install: it initializes the database
and asks for the login and password of the first account.

```bash
php bin/console wallabag:install --env=prod
```

If an error occurs at this step due to bad settings, clear the cache with
`php bin/console cache:clear --env=prod` before you run the installer again.

With this package, wallabag doesn't check for mandatory extensions used
in the application (these checks are made during `composer install`
when you have a dedicated web server, see above).

The static package requires each command to be appended by `--env=prod` as the static package is only usable as a prod environment (dev environment is not supported and won't work at all).

Now, read the next step to create your virtual host.

Then you can access your wallabag.

## Usage of wallabag.it

[wallabag.it](https://wallabag.it) is a paid service to use wallabag without installing it on a web server.

This service always ships the latest release of wallabag. [You can create your account here](https://app.wallabag.it/). Try it for free: you'll get a 14-day free trial with no limitation (no credit card information required).

## Installation with Docker or Docker compose

### Command to launch container

This example starts wallabag at `http://localhost:8080` using SQLite backend and persists its data to Docker named volumes:

```bash
docker run \
  -v wallabag-data:/var/www/wallabag/data \
  -v wallabag-images:/var/www/wallabag/web/assets/images \
  -p 8080:80 \
  -e APP_SECRET=change-me \
  -e WALLABAG_BASE_URL=http://localhost:8080 \
  -e DATABASE_URL=sqlite:////var/www/wallabag/data/db/wallabag.sqlite \
  wallabag/wallabag
```

The default username and password are `wallabag:wallabag`. For more information, see [wallabag on Docker Hub](https://hub.docker.com/r/wallabag/wallabag/).

## Third-party installation options

The wallabag development team does not endorse or recommend any of the third-party
providers listed below. This list is provided for information only, to help you
find available options for installing wallabag. Inclusion does not imply a
partnership with wallabag.

### Cloudron

Cloudron provides an easy way to install webapps on your server with a
focus on sysadmin automation and keeping apps updated. wallabag is
packaged as a Cloudron app and available to install directly from the
store.

[Install wallabag on your Cloudron](https://cloudron.io/store/org.wallabag.cloudronapp2.html)

### YunoHost

YunoHost provides an easy way to install webapps on your server with a
focus on sysadmin automation and keeping apps updated. wallabag is
packaged as an official YunoHost app and is available to install directly from the
official repository.

[![Install wallabag with YunoHost](https://install-app.yunohost.org/install-with-yunohost.png)](https://install-app.yunohost.org/?app=wallabag2)

### alwaysdata

alwaysdata's Marketplace allows to easily install wallabag (and many other
applications) on a Public or Private Cloud.

[Install wallabag on alwaysdata](https://www.alwaysdata.com/en/marketplace/wallabag/)

### Pethost

Pethost has a one-click template that runs the wallabag Docker image with
a persistent volume and HTTPS. It asks for a password and creates the
`wallabag` user with it, with sign-ups turned off.

[Install wallabag on Pethost](https://pethost.dev/templates/wallabag/)

### Weeny.Cloud

Weeny.Cloud runs wallabag on a VM with private HTTPS, SQLite and persistent images.
Setup replaces the default password with a generated one before publishing the HTTPS address.

[Install wallabag on Weeny.Cloud](https://weeny.cloud/deploy/wallabag)

### Hostim

Hostim has a one-click template that runs the wallabag Docker image with a
managed PostgreSQL database, a persistent volume for downloaded images, and
HTTPS. It generates the `wallabag` user's password on deploy and turns
sign-ups off.

[Install wallabag on Hostim](https://hostim.dev/docs/templates/wallabag/)

### ZopDay

ZopDay lets you deploy Docker-based applications to managed infrastructure or
to your own AWS/GCP account. The deploy link pre-fills the wallabag Docker
image (`wallabag/wallabag`) with port `80` already set.

[![Deploy to ZopDay](https://zop.dev/deploytozopday-inkhard.svg)](https://zop.dev/zopday/app/deploy?image=wallabag/wallabag&port=80&name=wallabag&utm_source=github&utm_medium=one_click&utm_content=wallabag)

### Simafri

Simafri has a step-by-step guide for running the official wallabag Docker
image on its managed VPS, with MariaDB, Redis and HTTPS through a reverse
proxy, from the first login to backups and upgrades. You keep root access to
the server, while Simafri handles its system updates, monitoring and
encrypted nightly backups kept off the machine.

[Install wallabag on Simafri](https://www.simafri.com/en/guides/self-host-wallabag/)

### Podway

Podway runs wallabag on its own small machine with a PostgreSQL 16
database, HTTPS, and an optional custom domain. It creates the
`wallabag` user with a generated password and turns sign-ups off.

[Install wallabag on Podway](https://podway.io/start?app=wallabag&ref=docs-wallabag)

### PikaPods

PikaPods provides managed wallabag hosting with tested automatic updates and
free SSL on your own domain.

[![Run on PikaPods](https://www.pikapods.com/static/run-button.svg)](https://www.pikapods.com/apps/wallabag)

### Synology

The SynoCommunity provides a package to install wallabag on your Synology NAS.

[Install wallabag with Synology](https://synocommunity.com/package/wallabag)

### Nife

Nife is an application platform for deploying and operating workloads across cloud, edge and private infrastructure from one control plane. wallabag is packaged in Nife's OpenHub one-click catalog and can be deployed in one click.

[Deploy wallabag on Nife](https://launch.nife.io/marketplace/Wallabag?autodeploy=true)

### Selfhost.dev

Deploy your own wallabag instance in one click on a dedicated cloud server. Selfhost.dev takes care of the initial setup, Docker configuration, persistent storage and HTTPS, so you can start using wallabag without dealing with server administration.

Get full root access, your own public IP and predictable pay-as-you-go pricing with no monthly commitments.

[Install wallabag on Selfhost.dev](https://selfhost.dev/deploy/wallabag/?utm_source=wallabag&utm_medium=docs&utm_campaign=oss_partnerships)
