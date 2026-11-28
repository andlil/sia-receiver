# SIA Receiver

An alarm receiver for **ANSI/SIA DC-09** (IP event reporting) with a web interface.
Written in plain PHP 8.2+ with SQLite and no external dependencies.

## Features

- Receives DC-09 messages over **TCP and UDP** on a configurable port
- Supports **SIA-DCS** (SIA DC-03 format) and **NULL** link tests. Contact ID (ADM-CID) is not
  supported and is answered with `DUH`.
- **AES-128/192/256 encryption** (CBC). Keys can be entered or generated in HEX or ASCII
- Correct responses: `ACK` (encrypted when the message was encrypted), `NAK` with
  the receiver's time for CRC or timestamp errors, and `DUH` for messages it cannot handle
- Timestamp window check (replay protection), detection of retransmissions,
  and extended data (`[X]` longitude, `[Y]` latitude, `[M]` MAC, `[V]` verification and others)
- Multiple **transmitters**, each with an account number, key, and named
  **areas**, **zones (sections)** and **users**
- **Supervision**: creates a `SUPV_LOST` event if a transmitter goes silent and
  `SUPV_OK` when it is heard again
- **Rules** decide which events trigger an action: code patterns with wildcards and
  exclusions, area/zone filters and presets (burglary, fire, tamper, trouble…)
- **Actions**:
  - **Pushover** with priority from -2 to 2. Emergency priority (2) repeats until someone
    acknowledges it in the Pushover app.
  - **E-mail** over SMTP (STARTTLS/SSL) or PHP `mail()`
  - **ntfy**
  - **Webhook** (JSON, optionally HMAC-signed), e.g. for Home Assistant or Node-RED
- **Google Maps links** for events that carry a position (`[X]` longitude and `[Y]` latitude):
  in the event log, on the event page and in notifications
- Live-updating event log with filters, search and per-event detail including the raw message.
  Periodic tests (`RP`) are hidden by default and can be shown with *Show periodic tests*.
- No built-in login: it is a single-user application, protected by a reverse proxy
  (see [Protecting the web interface](#protecting-the-web-interface))

## Architecture

```
bin/receiver.php   DC-09 listener (TCP/UDP) - parses, replies and stores events
bin/worker.php     Sends notifications, polls Pushover receipts, supervision, cleanup
public/            Web interface (point the web server's document root here)
lib/               Shared code (protocol, rules, notifiers)
data/              SQLite database (created automatically)
Dockerfile         Container image (see docker-compose.yml)
```

The receiver only writes to the database and replies immediately. Notifications are
sent by the worker, so a slow notification service never delays an `ACK` to a panel.

## Installation with Docker (recommended)

A ready-made image is published to GitHub Container Registry:
`ghcr.io/andlil/sia-receiver` (for amd64 and arm64, including Raspberry Pi 4/5).

Copy [`docker-compose.yml`](docker-compose.yml) to the server and start it:

```bash
docker compose up -d
```

- Web interface: `http://<host>:8080`. It has no login, so protect it with a reverse proxy
  (see [Protecting the web interface](#protecting-the-web-interface)).
- Alarm receiver: point the panel at `<host>:12128` (TCP or UDP).

The same image runs as three services: `web` (Apache + PHP), `receiver` (the DC-09
listener) and `worker` (notifications and supervision). They share the SQLite database
in the `sia-data` volume, mounted at `/data`. Back up that volume.

### Environment variables

| Variable | Default | Purpose |
|----------|---------|---------|
| `TZ` | `Europe/Stockholm` | Time zone for the log and notifications |
| `SIA_LISTEN_PORT` | `12128` | Receiver port inside the container. It must match the receiver's port mapping and is read-only in the web interface. |
| `SIA_LISTEN_ADDRESS` | | Listen address. Normally not needed in Docker. |
| `SIA_DB` | `/data/sia-receiver.sqlite` | Database file |

To use another external port for the panels, change only the left side of the
mapping, e.g. `"5000:12128/tcp"` and `"5000:12128/udp"`.

### Notes

- **Bind mount:** if you use a directory instead of the named volume, it must be writable
  by `www-data` (uid 33): `sudo chown 33:33 ./data`.
- **Sender IP:** with Docker's default port publishing the log shows the panel's real IP. If
  it shows the Docker gateway (e.g. `172.18.0.1`), run the receiver with `network_mode: host`.

### Automatic image builds

[`.github/workflows/docker.yml`](.github/workflows/docker.yml) runs on every push and pull request:

1. It builds the image and runs the test suite inside it.
2. It builds for `linux/amd64` and `linux/arm64` and pushes the image to `ghcr.io/andlil/sia-receiver`.
   Pull requests are built and tested but not pushed.

| Event | Image tags |
|-------|------------|
| Push to `main` | `latest`, `main`, `sha-<commit>` |
| Push to another branch | `<branch>`, `sha-<commit>` |
| Tag `v1.2.3` | `1.2.3`, `1.2`, `sha-<commit>` |

Pin a specific version in production with e.g. `image: ghcr.io/andlil/sia-receiver:sha-abc1234`
or a release tag.

The first published package is private on GitHub. Either make it public under
*GitHub → Packages → sia-receiver → Package settings → Change visibility*, or log in on
the server first with `docker login ghcr.io` and a personal access token with `read:packages`.

To build the image yourself, run `docker build -t sia-receiver .`, or replace `image:` with
`build: .` in `docker-compose.yml`.

## Installation without Docker

Requirements: PHP 8.2 or later with `pdo_sqlite`, `openssl`, `curl`, `mbstring`
and preferably `pcntl`.

```bash
sudo apt install php-cli php-fpm php-sqlite3 php-curl php-mbstring
sudo git clone https://github.com/andlil/sia-receiver /opt/sia-receiver
sudo chown -R www-data:www-data /opt/sia-receiver/data
```

Start the background services:

```bash
sudo cp /opt/sia-receiver/systemd/sia-*.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now sia-receiver sia-worker
```

Configure the web server with `public/` as the document root
(see `systemd/nginx-example.conf`) and protect it as described in
[Protecting the web interface](#protecting-the-web-interface). For a quick local test you can run:

```bash
php -S 127.0.0.1:8080 -t public
```

Open the receiver port (default **12128**, TCP and UDP) in the firewall.

## Getting started

1. **Settings**: choose the port, enter your Pushover application token and default user key,
   and the SMTP settings.
2. **Transmitters → New transmitter**: enter the account number the panel reports with,
   generate a key and enter the same key in the panel. Name areas, zones and users.
3. **Rules → New rule**: choose which events trigger an action and how. Use
   *Save and send test* to check the delivery.
4. Point the panel at the server's IP and port, using protocol SIA DC-09 with the SIA-DCS format.

Messages from unknown accounts are logged as protocol errors, and the *Transmitters* page
lists them with a shortcut to create a matching transmitter.

### Event log, periodic tests and positions

- **Periodic tests** (`RP`) and link tests are stored but hidden in the log by default. Tick
  *Show periodic tests* to see them.
- **Missing tests:** set *Expected time between periodic tests* on the transmitter page. If nothing
  arrives in that time, the log shows a *Periodic test missing* event (`SUPV_LOST`), which rules can
  act on. The page also shows the interval it has observed between the latest tests and suggests
  a setting.
- **Positions:** when a message carries a position in its extended data (`[X]` longitude,
  `[Y]` latitude), the log and the event page show a *Show on map* link to Google Maps. The
  link is also added to notifications: as a button in Pushover and ntfy, and in the text through
  the `{map_url}` placeholder, which is part of the default message. Decimal degrees
  (`N59.3293`, `-18.0686`), degrees and minutes (`N59 19.758`), degrees.minutes.seconds
  (`N59.19.45`), NMEA style (`5919.758`) and the Ajax format with the hemisphere between
  degrees and minutes (`59N19.7580000`, `018E04.1160000`) are understood.

## Code lists and custom codes

Some panels use event codes in their own way. Each transmitter has a **code list**:

| Code list | Use for |
|-----------|---------|
| Standard SIA | Panels that follow the standard SIA code table |
| Ajax Hub (OS Malevich 2.43) | Ajax hubs |

Choose the list on the transmitter page. The **default code list** under *Settings* is
preselected for new transmitters and used for messages from unknown accounts. The
*Transmitters* page shows which list each transmitter uses.

Each transmitter also has a field for **custom codes**. When a code is looked up, the
transmitter's custom codes are checked first, then its code list, then the standard
SIA table.

Custom codes are written one per line:

```
# CODE | Description | category | address type
NL  | Night mode on          | openclose | user
XL  | Device lost connection | trouble   | zone
```

The code is a two-letter SIA code. The categories are `alarm`,
`restore`, `trouble`, `openclose`, `test`, `info` and `supervision`, and the address type is
`zone`, `user`, `area` or `none`. When you find a code that is shown as *Unknown* in the log,
add it here.

### Ajax Hub

Select the **Ajax Hub** code list for Ajax hubs. It is based on Ajax's own SIA code list
(OS Malevich 2.43, including Ajax video devices) and contains 144 SIA codes, each with a
short description such as `BA` → *Intrusion alarm*. The list is in `lib/profiles/ajax.php`.

Things that differ from the standard tables:

- **One code, many events.** Ajax reuses codes across devices, e.g. `BA` covers glass break,
  motion, door contacts, shock, tilt and more. The zone tells which device sent it, so name the
  zones on the transmitter page.
- **Ajax-specific codes**, e.g. `XL`/`XC` device connection lost/restored, `YP`/`YQ` power
  supply fault/restored, `SM`/`SC` device moved, `PF`/`PO` photo/Wings channel, `AB`/`OC` alarm
  aborted, `NL`/`NP` night mode on/off, `RP` keepalive and the camera codes
  `VM`/`VH`/`VP`/`VC`/`VL`.
- **Categories follow Ajax's event types.** For example, tamper (`TA`) is a *Malfunction* in
  Ajax and is shown as Trouble here. Hold-up/duress (`HA`, `ND`) is treated as an alarm.

If Ajax adds or changes a code, add it as a custom code on the transmitter page.

Tips for Ajax:

- In the Ajax PRO app, add a monitoring station for the hub with the SIA DC-09 protocol, this
  server's IP and port, an object/account number (hex) and, preferably, encryption with
  the same key as the transmitter here.
- Set the transmitter's **expected time between periodic tests** a bit longer than the hub's
  ping interval (e.g. ping every 60 s → 150 s) to be alerted if the hub goes offline.
- Use the **Night mode** preset in rules to get notified about night mode changes, and
  exclude `RP` from broad rules (`*,!RP`) to avoid a notification for every keepalive.

## Rule codes

| Pattern | Matches |
|---------|---------|
| `BA` | Burglary alarm |
| `BA,FA,PA` | Burglary, fire or panic alarm |
| `XL` | Ajax: device connection lost (with the Ajax code list) |
| `Y*` | All codes starting with Y |
| `*,!RP` | Everything except periodic tests |
| `SUPV_LOST` | Periodic test missing |

## Testing

```bash
php tests/run.php
```

`bin/sia-send.php` works as a test transmitter:

```bash
# Unencrypted SIA burglary alarm in area 1, zone 5
php bin/sia-send.php --account=1234 --data="Nri1/BA05"

# Encrypted over UDP with position data
php bin/sia-send.php --account=1234 --data="Nri1/BA05" \
    --key=000102030405060708090A0B0C0D0E0F --udp --ext="X:E18.0686,Y:N59.3293"

# Link test
php bin/sia-send.php --account=1234 --type=NULL
```

## Protocol notes

- CRC: CRC-16/ARC over everything from the first quote up to the final `<CR>`.
- Encrypted payload: `[` followed by hex-encoded AES-CBC with a zero IV. The plaintext is
  `<pad>|<data>][<x-data>]<timestamp>`.
- Encrypted messages must carry a timestamp in UTC. The default window is 40 s behind and
  20 s ahead, and both limits can be changed under Settings.
- The receiver accepts the data block both with and without a leading `#acct|`, so panels
  that differ on this detail still work.

## Protecting the web interface

The web interface has **no login**. It is a single-user application, and anyone who can reach
it can change transmitters, keys and settings. Protect it with a reverse proxy that handles HTTPS
and authentication, for example Caddy, Traefik, nginx, Authelia or Cloudflare Access, and do
not publish port 8080 directly on the internet.

Example with Caddy and basic authentication (create the hash with `caddy hash-password`):

```
alarm.example.com {
    basic_auth {
        admin $2a$14$...hash...
    }
    reverse_proxy 127.0.0.1:8080
}
```

With Docker you can then publish the web port on localhost only, so it is reachable only
through the proxy:

```yaml
  web:
    ports:
      - "127.0.0.1:8080:80"
```

The alarm receiver port (12128) is separate and must still be reachable by the panels.

## Security

- Only `public/` should be exposed by the web server. The database lives in `data/`.
- Keys and SMTP passwords are stored in plain text in SQLite. Protect the file system.
- Forms are protected against cross-site request forgery with CSRF tokens.
