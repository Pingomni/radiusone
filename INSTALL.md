# Installing RadiusOne

One script, `install.sh`, turns a fresh Ubuntu 24.04 server into a running RadiusOne system: web portal,
database and FreeRADIUS, connected and secured. Nothing needs to be installed beforehand.

- [Requirements](#requirements)
- [Install](#install)
- [Options](#options)
- [What the installer does](#what-the-installer-does)
- [After installing](#after-installing)
- [Connecting a router](#connecting-a-router)
- [Where things are](#where-things-are)
- [Ports](#ports)
- [Running it again and updating](#running-it-again-and-updating)
- [Troubleshooting](#troubleshooting)

## Requirements

| | |
| --- | --- |
| Operating system | **Ubuntu 24.04 LTS** (server or minimal). The script stops on any other version. |
| Access | `root`, or a user who can run `sudo` |
| Internet | Needed during the install (Ubuntu packages; from the source also Node.js and the PHP and JavaScript libraries) |
| Server | A fresh server is best. 2 CPU cores, 4 GB RAM and 20 GB disk are enough to start; give the database more memory for thousands of clients. |
| Domain (optional) | A DNS name pointing at the server, if you want a trusted Let's Encrypt certificate |

The script refuses to run on a server that already has a `radius` database or an older RadiusOne install
that it did not create, so it cannot overwrite an existing system by accident (see `--force`).

## Install

From a release (`radiusone-X.Y.Z.tar.gz` on the GitHub releases page: the libraries and web pages are
included, so the server needs no Node.js or Composer):

```bash
sudo mkdir /opt/radiusone
curl -fsSL https://github.com/Pingomni/radiusone/releases/download/vX.Y.Z/radiusone-X.Y.Z.tar.gz \
  | sudo tar -xz -C /opt/radiusone --strip-components=1
cd /opt/radiusone
sudo bash install.sh
```

Or from the source, which the installer builds:

```bash
sudo apt-get install -y git          # if git is not there yet
git clone <repository URL> /opt/radiusone
cd /opt/radiusone
sudo bash install.sh
```

Use `/opt/radiusone`: the updater (`radiusone-update`) installs new releases there. The install takes a few
minutes. Each stage is printed as it runs (`==> Installing packages ...`). If a stage fails, the script
stops there and says which one.

At the end you see a summary like this:

```
==> RadiusOne v2.0.0 is installed.

    nginx          running
    php8.3-fpm     running
    mariadb        running
    freeradius     running
    cron           running
    login page     HTTP 200

    Portal:    https://203.0.113.10
    Username:  admin
    Password:  6f1c0e9a2b7d4c8e5a3f1b90

    The password is shown only now: save it. ...
```

**Save the password straight away.** It is shown only once and is not stored anywhere in readable form.

## Options

| Option | Default | What it does |
| --- | --- | --- |
| `--domain NAME` | the server's first IP address | The name or IP the portal is reached on. Used for the web address and the certificate. |
| `--email ADDRESS` | none | With a real `--domain`: requests a free Let's Encrypt certificate for it. The domain must already point at this server, and port 80 must be reachable from the internet. Without this option a self-signed certificate is used. |
| `--admin-user NAME` | `admin` | Username of the first administrator (3–80 letters, digits, `.`, `-`, `_`) |
| `--admin-email ADDR` | `admin@<domain>` | Email of the first administrator |
| `--timezone ZONE` | unchanged | Sets the server time zone before anything is installed, e.g. `Europe/Tirane`. Billing dates and expiry times follow it. Choose it now: changing it later (Settings → Regional) has to convert stored times. |
| `--force` | off | Runs even though the server already has a `radius` database or an older install. Existing data is kept, but the web, FreeRADIUS and cron configuration files are replaced. |
| `--help` | | Shows the options |

Examples:

```bash
# Quick start on an IP address, self-signed certificate
sudo bash install.sh

# Production with a domain, trusted certificate and local time zone
sudo bash install.sh --domain radius.example.com --email it@example.com --timezone Europe/Tirane

# Your own administrator name
sudo bash install.sh --domain radius.example.com --admin-user jane --admin-email jane@example.com
```

## What the installer does

1. **Checks the server.** Ubuntu 24.04, root, the project folder and the options.
2. **Installs packages.** Everything that is missing comes from Ubuntu's repositories; anything already
   installed is left as it is.
   - nginx (web server)
   - MariaDB server and client
   - FreeRADIUS, its MySQL module and `radclient` (used to disconnect sessions)
   - PHP 8.3: FPM, command line, and the mysql, mbstring, xml, curl, zip, intl and bcmath extensions
   - Composer, curl, git, unzip, openssl, sudo, cron, logrotate, ping
   - certbot, only with `--email`
   - **Node.js 22** from nodejs.org, with its checksum verified. It is only used to build the web pages
     (Ubuntu's own Node.js is too old), and only if a recent enough version is not already installed.
3. **Generates keys and passwords.** Random values for the encryption key that protects saved router,
   SNMP and gateway credentials, and for four database users, one per role:

   | Database user | Used by | Can do |
   | --- | --- | --- |
   | `radiusone_portal` | the web portal and its scheduled jobs | read and write the tables it manages, nothing else |
   | `radiusone_radius` | FreeRADIUS | read users, groups and the NAS list; write accounting and login records |
   | `radiusone_migration` | database upgrades (`radiusone:migrate`) | change the schema |
   | `radiusone_backup` | the nightly backup | read only |

   They are saved in `/etc/radiusone/` and readable only by root (the portal's file also by the web
   server). None of them is shown, because you never need to type them.
4. **Creates the database.** A `radius` database (UTF-8), the four users, FreeRADIUS's standard tables, then
   the application's tables through its own migrations. The exact permissions are in
   `ops/install/grants.sql`.
5. **Sets up the application.** Writes `.env` (production mode, HTTPS only, secure cookies), installs the
   PHP libraries, generates the application key and builds the web pages.
6. **Connects FreeRADIUS to the database.**
   - Users, groups and accounting come from the database.
   - The NAS list comes from the portal. Only NAS devices that are switched on, and not being removed, are
     accepted as RADIUS clients.
   - Passwords are never written to the login log.
   - Simultaneous-Use (the per-customer session limit) is enforced.

   The original files are kept next to the changed ones as `*.radiusone-orig`. The configuration is checked
   (`freeradius -C`) before FreeRADIUS is restarted.
7. **Configures HTTPS and the web server.** HTTP redirects to HTTPS. A self-signed certificate is created
   (valid 10 years), or a Let's Encrypt one with `--email`, which renews by itself. Uploads are allowed up to
   24 MB per request, for ID documents on the client form.
8. **Schedules jobs and backups.**
   - The app's scheduler runs every minute: billing at 03:15, SNMP polling, admin alerts, expiry,
     notifications, network changes and clean-up.
   - The database and documents are backed up nightly at 02:15.
   - Log rotation is set up.
   - Small root helpers and a narrow `sudo` rule are installed so the portal's **Restart** buttons, the
     **time zone** switch and **Back up now** work, and nothing else.
   - If the `ufw` firewall is active, ports 80, 443, 1812/udp and 1813/udp are opened.
9. **Creates the first administrator**, a superadmin with a random 24-character password, and prints it.
   If the portal already has users, none is created.

## After installing

1. **Open the portal** at the address shown, e.g. `https://radius.example.com`.
   With a self-signed certificate the browser warns once; choose *Advanced → Continue*.
2. **Sign in** with the username and password from the summary.
3. **Set up two-factor authentication.** Scan the QR code with an authenticator app (Google Authenticator,
   Microsoft Authenticator, 1Password...) and enter the 6-digit code. This is required for every operator.
4. **Change the password** if you like: *Profile → Password*.
5. **Set the basics** under *Settings*: company name and logo (Branding), currency and time zone (Regional),
   email or SMS gateways (Notifications), and remote backup copies (Backups).
6. **Create service plans** under *Services* (speeds, price, billing period).
7. **Add your routers** under *NAS* (see below), then your **clients**.

## Connecting a router

1. In the portal: *NAS → New NAS device*. Enter the router's IP address (the address it sends RADIUS from),
   a name, the vendor and a shared secret.
2. **Restart FreeRADIUS** so it loads the new NAS: *Monitoring → RADIUS server → Restart*. Until then the
   NAS list shows *Waiting for update*.
3. On the router, follow the steps on the NAS page's *Router setup* tab. For MikroTik RouterOS:
   - `/radius add address=<this server> secret=<shared secret> service=ppp src-address=<NAS IP>`
   - `/ppp aaa set use-radius=yes interim-update=1m`
   - `/radius incoming set accept=yes port=3799` (lets the portal disconnect sessions)
   - Optional: SNMP for monitoring (*NAS → SNMP* tab), and the RouterOS API (*NAS → API* tab)

MikroTik RouterOS PPPoE is tested end to end. Cisco IOS XE is marked *Beta*: it follows Cisco's documentation
but has not been tested on a real router yet. DHCP (MAC) login is not finished yet; see the project notes.

## Where things are

| What | Where |
| --- | --- |
| Project (code, `.env`) | `/opt/radiusone` |
| Keys and database passwords | `/etc/radiusone/portal.env`, `radius.env`, `migration.env`, `backup.env` |
| Customer documents, logos | `/var/lib/radiusone/` |
| Backups | `/var/backups/radiusone/` (status in `status.json`; remote copies under *Settings → Backups*) |
| Job logs | `/var/log/radiusone/` (scheduler, billing, SNMP, alerts, `backup.log`...) |
| Updates | `/usr/local/sbin/radiusone-update`; progress and log in `/var/lib/radiusone/update-status/` |
| App log | `storage/logs/` in the project folder |
| Scheduled jobs | `/etc/cron.d/radiusone` |
| Web server | `/etc/nginx/sites-available/radiusone` |
| Certificate | `/etc/ssl/radiusone/` (self-signed) or `/etc/letsencrypt/live/<domain>/` |
| FreeRADIUS | `/etc/freeradius/3.0/mods-available/sql`, `mods-config/sql/main/mysql/queries.conf`, `sites-available/default` |
| Portal helpers | `/usr/local/sbin/radiusone-*`, `/etc/sudoers.d/radiusone`, `radiusone-update.path` |

## Ports

| Port | Protocol | From | For |
| --- | --- | --- | --- |
| 80 | TCP | browsers, Let's Encrypt | redirect to HTTPS, certificate checks |
| 443 | TCP | browsers | the portal |
| 1812 | UDP | your routers | RADIUS authentication |
| 1813 | UDP | your routers | RADIUS accounting |
| 2162 | UDP | your OLTs | SNMP traps, if you set them up |

Outgoing, the server reaches your routers on UDP 3799 (disconnect/CoA), UDP 161 (SNMP, if set up) and
TCP 8729 (RouterOS API, if switched on). MariaDB (3306) listens only on the server itself.

## Debugging a router

Open the router under *NAS*, then the **Diagnostics** tab:

- **Connection checklist:** whether the NAS is on and loaded, FreeRADIUS is running and listening, the firewall allows
  it, and whether logins and accounting are arriving.
- **60-second packet test:** press **Start** and try a login on the router. It says whether requests arrive and whether
  the server answers, and checks signed requests against the saved shared secret. The packets stay in memory, readable
  only by root and the web server, and are deleted after 15 minutes.
- **Recent errors:** FreeRADIUS's errors and rejected logins in plain words, with how to fix them.

The *NAS* list also warns about addresses that send RADIUS requests but aren't routers here, with **Add as NAS**. That
is often a router behind NAT. Addresses you don't recognise may be scanners on the internet, so don't add those.

Per-router login counts need FreeRADIUS's login logging. New installs have it on. On an updated server it starts after
the next FreeRADIUS restart (*Monitoring → RADIUS server → Restart*).

For the full detail, stop the service and run it in debug mode. **RADIUS is down for all customers while it runs**, so
use it in a quiet period:

```bash
sudo systemctl stop freeradius
sudo freeradius -X
# Ctrl+C when done, then:
sudo systemctl start freeradius
```

## OLT and client mapping

**OLT** in the menu reads a Huawei MA5800-X7 and shows each ONU's port, status, signal and last disconnect, and which client
is on it. The portal **only reads** an OLT until you turn on **Allow changes from the portal** for it. Until then nothing is
written over SNMP, and its telnet client can send only `display` commands and the lines needed to reach them.

Before adding the OLT:

- **This server must reach the OLT's management address,** on UDP 161 for SNMP and TCP 23 for telnet (both ports can be changed on the form). Allow this server
  in any ACL on the OLT.
- **Use a read-only SNMP community.** On the OLT: `snmp-agent community read <name>` and
  `snmp-agent sys-info version v2c`. SNMP v3 is also supported.
- **Add a read-write community too:** `snmp-agent community write <name>`. With SNMP v3 the same user is used, so it
  needs write rights. See [What goes over SNMP](#what-goes-over-snmp).
- **Telnet is not encrypted.** It gives the MACs behind each ONU, which is how clients are found automatically, and
  everything SNMP cannot change. Keep it on your management network.

The form needs all of them: the telnet port, username and password, and the SNMP port and both communities.

Then use **OLT → New OLT** and press **Test connection**. The ONU list is read every 5 minutes, and the MAC table every 15.

**Managing ONUs.** Under **OLT → Edit**, turn on **Allow changes from the portal**. The telnet user then needs the right to
configure on the OLT. After that:

- **OLT → New ONUs** lists ONUs that are plugged in but not added, and adds one with the line profile, service profile, VLAN
  and traffic tables you choose. A client's **ONU** tab has the same, and links the new ONU to that client.
- **An ONU's page** (click its serial number) shows its live state, signal, internet connection and LAN ports, and has
  **Restart**, **Turn off**, **Turn on**, the description, and **Remove from the OLT**.
- **Presets:** on **New ONUs**, **Save as preset** keeps the mode, profiles, VLAN and traffic tables under a name; choosing a
  preset fills the form for the next ONU of that kind.
- **Reject new ONUs below (dBm)** (OLT → Edit): a new ONU is given a minute to come online; if it receives less light than
  this, it is taken off the OLT again and the page says what it measured. Empty means no limit.
- **Many ONUs at once:** tick ONUs in the **ONUs** list and use **Bulk actions** to restart them or turn them off or on (up to
  200 at a time). One that cannot be changed does not stop the others.
- **Move to another port** (an ONU's page → Manage): the ONU is removed and added on the other PON port of the same OLT with
  the same profiles, internet settings and service ports. If the new port refuses it, it is put back as it was. An ONU whose
  PPPoE password is set on the OLT cannot be moved this way, because the OLT does not give passwords back.
- **PON outage alert:** when every ONU of a PON port is offline, or three or more that are at least half of the working ones
  go offline within ten minutes, it shows on **Monitoring** and, with the **OLT problem** check on under Settings →
  Notifications → Admin alerts, is sent with the port, the count and the probable cause (fibre or power).
- Before any change the portal checks the serial number on the OLT, and every change is in the audit log with the commands sent.
- **Save config** (on the OLT's page) has the OLT write its running configuration to its own storage, so changes survive a
  restart of the OLT. The portal does not save by itself after each change: use the button, or rely on the OLT's own
  autosave (`display autosave configuration`).
- **Add new ONUs automatically** (OLT → Edit, once the OLT has a preset): each minute the portal asks the OLT over SNMP
  whether a new ONU is plugged in, and adds it with that preset, described as "New" and its serial number. The lowest
  signal for a new ONU applies. One that cannot be added is noted in the OLT's history and tried again after an hour. Off
  until a preset is chosen; anyone who can plug an ONU into your fibre then gets that preset's service.
- **Turn off the ONU of a blocked client** (OLT → Edit, off by default): while every client linked to an ONU has no
  service (disabled, suspended, archived, or expired on a plan with no restricted service) the portal turns the ONU off on
  the OLT, and turns it on again within a minute of a client having service. It only undoes its own work: an ONU an
  operator turned off stays off, and one an operator turned back on by hand is left on until the client has service
  again. An expired client on a plan with restricted service keeps its ONU, so it can reach the payment page. Turning the
  option off turns on again what the portal turned off.
- **Name the ONU after its client** (OLT → Edit, off by default): an ONU whose name on the OLT is its client's ("Name
  username", as the portal names an ONU added for a client, or the username alone) is renamed when the client is; an
  address kept after the name stays. A name typed by hand is never changed, and one changed by hand stops following.
- Both are in the OLT's history with the client and the reason. A change the OLT refuses is noted once and tried again
  every ten minutes.
- If another system such as SmartOLT also adds ONUs to the same OLT, use only one of them for that.

**More from the OLT.** Its page also shows its software, uptime, power use and fan speeds, each port's optics and VLANs, its
VLANs and profiles, and a history of what was done from the portal. With telnet on, the portal keeps a sealed copy of the
OLT's configuration each day it changed (**Config backups**), and **Export MAC table** downloads the MAC table as a file.

### What goes over SNMP

These changes are one SNMP request each and take well under a second. If the OLT does not answer over SNMP, or it was
saved before 3.4 and has no read-write community yet, the same changes go over telnet. Everything else (adding and removing ONUs, their internet
settings, speeds, VLANs, restarting every ONU of a port, the terminal) is telnet only.

| Change | Object (HUAWEI-XPON-MIB unless said) | OID | Value written |
| --- | --- | --- | --- |
| Restart an ONU | hwGponDeviceOntControlReset | 1.3.6.1.4.1.2011.6.128.1.1.2.46.1.2.*ifIndex*.*ONU* | 1 |
| Turn an ONU off or on | hwGponDeviceOntControlActive | …2.46.1.1.*ifIndex*.*ONU* | 2 off, 1 on |
| ONU description | hwGponDeviceOntDespt | …2.43.1.9.*ifIndex*.*ONU* | text |
| An ONU's LAN port off or on | hwGponDeviceOntEthernetOperateStatus | …2.62.1.5.*ifIndex*.*ONU*.*port* | 2 off, 1 on |
| Autofind on a PON port | hwGponDeviceOltControlAutofindOntEnable | …2.21.1.4.*ifIndex* | 1 on, 2 off |
| A PON port off or on | ifAdminStatus (IF-MIB) | 1.3.6.1.2.1.2.2.1.7.*ifIndex* | 2 off, 1 on |

*ifIndex* is the PON port's interface number, which the portal looks up in the OLT's own interface list (ifDescr). Before
an ONU is changed the portal reads hwGponDeviceOntSn (…2.43.1.3) at that position and stops if the serial number is not the
one it expects; after a change it reads the value back. The OLT refuses a value it already has, so an unchanged setting is
not sent. **Test connection** checks the write community without changing anything. Checked on an MA5800-X7 with
V100R018C00.

### SNMP traps

Without traps an ONU that goes offline shows at the next read, up to five minutes later. With traps the OLT tells the
portal at once, and the portal reads that OLT's ONU list within seconds, so the list and the PON outage alert follow
quickly. The portal listens on **UDP 2162** (`OLT_TRAP_PORT` in `.env` changes it); the trap is only a signal to read,
nothing in it is stored. On the OLT, with this server's address and the read-only community:

```
snmp-agent trap enable standard
snmp-agent target-host trap-paramsname radiusone v2c securityname <read-only community>
snmp-agent target-host trap-hostname radiusone address <this server> udp-port 2162 trap-paramsname radiusone
```

The OLT must be able to reach this server on UDP 2162: allow it in any firewall between them, and under **Settings →
Firewall** if that is on. A trap is accepted from an OLT's own address, or, for an OLT behind NAT, when it carries that
OLT's read-only community. SNMP v1 and v2c traps are understood. The OLT's page shows when the last trap arrived.

**How clients are linked** (see **OLT → Client mapping**):

- **From the session:** when an online client's MAC is behind exactly one ONU, the client is linked to it.
- **From the description:** when an ONU's description on the OLT matches a username, and only one ONU has it.
- **By hand:** on the client's **ONU** tab, enter the serial number.

**Check line.** A client's **Overview** opens with **Line**: one answer to why the customer has, or has not, internet,
and what it rests on (account, session, ONU, signal, the other ONUs on the same PON port, drops in 24 hours). It tells a
blocked or expired account, an ONU turned off, a PON outage, power off at the customer, a fibre cut, a weak signal, an
unstable line, a rejected login and a router that is not dialling apart. It opens from the OLT's last read; **Check now**
asks the OLT about that one ONU and adds its LAN ports. From there, and from the client's **ONU** tab, the ONU can be
restarted or turned off and on, and a LAN port turned off or on, without opening the OLT's pages. When a client with an
ONU is archived, its ONU tab offers **Remove from the OLT**.

**Monitoring** shows a card for each OLT, and **Needs attention** lists a failed read, an OLT no longer being read, and a PON
port with two or more ONUs that all went offline in the last 24 hours. A faulty card, a power input fault, a fan fault, a card at 75 °C or more, a card's CPU at 90 % or more, and an uplink that's down are listed too. The
OLT's page has tabs for **Ports** (state, speed, traffic, errors), **Cards** (status, CPU, memory, temperature, power input, and fans
if the OLT reports them) and **Graphs** over up to 7 days. Cards and ports are read every minute.

A link is kept by serial number, so it survives the ONU moving to another port. It is never replaced automatically: if a
client's session later points to another ONU, *Client mapping* shows it under **Session points elsewhere** for you to
decide. After you unlink a client, it isn't linked automatically again.

## Firewall

**Settings → Firewall** manages this server's firewall from the portal, using nftables. It starts **off**. The
first time you open the page, it fills in a template you can change:

- **Management networks:** the address you opened the page from. SSH and the portal are always open to these
  networks, whatever the rules say.
- **Rules:** the portal (TCP 80 and 443) from anywhere, and RADIUS (UDP 1812 and 1813) from your routers.

Everything else coming in is dropped. Replies to the server's own connections, such as CoA, SNMP and the
RouterOS API, still get through.

- **Turn on / Turn off:** switches the firewall. Turning it off keeps your rules for next time.
- **Rules:** add, edit, reorder or switch off rules, or block an address for a limited time. **Restore the
  template** brings back the starting rules. While the firewall is on, changes wait until you press **Apply
  changes**.
- **"routers" as a source** means the addresses under NAS. It follows them by themselves within a minute, with no
  Apply. A router listed by name instead of an address isn't included; the page warns you about it.

**You can't lock yourself out by accident.** After you turn it on or apply, your browser has a minute to reach
the server again, or the previous rules come back by themselves. Confirmed rules load again at boot.

If you still can't reach the portal, turn it off from the server's console:

```bash
sudo radiusone-firewall off
```

If `ufw` is active too, both firewalls apply, so a port has to be open in both. The page warns you about this.

## Running it again and updating

Running `install.sh` again is safe. It keeps the keys, database passwords, data and administrators, and
re-applies the configuration. Use it to repair a broken setup, or to switch to Let's Encrypt later:

```bash
sudo bash install.sh --domain radius.example.com --email it@example.com
```

### Updating from the portal

*Settings → Overview → Software update* shows the installed version. **Check for updates** reads the latest
release on GitHub and shows what changed; **Install RadiusOne x.y.z** installs it. The portal only leaves a
request; `radiusone-update` installs it as root (started by `radiusone-update.path`, as DNSOne does):

1. The release (`radiusone-x.y.z.tar.gz`) is downloaded and its checksum checked.
2. The database is backed up and the app folder archived.
3. The portal pauses (maintenance mode) for a few minutes. RADIUS keeps authenticating customers.
4. The new files are copied in (`.env`, `storage` and uploads stay), database migrations and permissions are
   applied, the helpers are refreshed and the portal comes back.

The page shows the progress and reloads when it is done. If a step fails, the previous version comes back
and the page says where it stopped; the full log is in `/var/lib/radiusone/update-status/update.log`.

Only **releases** are installed: version tags such as `v2.3.0` with their download (see
[CHANGELOG.md](CHANGELOG.md)). The server needs no git, Node.js or Composer, and no access to the repository
beyond the public releases.

### Updating by hand

```bash
sudo radiusone-update --check     # what is installed and what is available
sudo radiusone-update             # install the latest release
sudo radiusone-update v2.3.0      # install that release
```

### Servers installed before 2.3

Before 2.3 RadiusOne used the names of the project it grew from: the app in `/opt/freeradius-web-laravel`,
the folders `/etc/freeradius-web`, `/var/lib/freeradius-web`..., the database accounts `frweb_*` and the
`frweb-*` helpers. 2.3 moves such a server to the RadiusOne names in two steps:

1. **Install 2.3** with the update button as usual. It still installs in the old folder.
2. **Finish moving to RadiusOne** appears under *Software update*: it moves the app to `/opt/radiusone` and
   the folders to their `radiusone` names, renames the database accounts (`RENAME USER` keeps their passwords
   and rights), and rewrites `.env`, cron, logrotate, nginx, sudoers and FreeRADIUS's SQL login. The old paths
   stay as links, so scripts that name them keep working. Operators sign in once more afterwards.

Or both steps in one go, on the server:

```bash
curl -fsSL https://raw.githubusercontent.com/Pingomni/radiusone/v2.3.0/ops/radiusone-update | sudo bash -s v2.3.0
```

To see first what the move changes, without changing anything (from the 2.3 app folder):
`sudo bash ops/radiusone-upgrade-2.3 --dry-run`. It backs up the database and archives every file it changes
in `/var/backups/radiusone-move-<date>/`; if a step fails it puts everything back.

## Troubleshooting

| Problem | What to check |
| --- | --- |
| The script stops with *Install failed: line N* | The line above says which stage failed. Fix the cause (often no internet, or a package mirror) and run `sudo bash install.sh` again. |
| *this server already has a 'radius' database* | The server was used before. Use a fresh server, or `--force` if you are sure the database can stay as it is. |
| *Let's Encrypt failed* | The domain must point at this server and port 80 must be open from the internet. The self-signed certificate stays in place; run the installer again once DNS is right. |
| The login page does not open | `systemctl status nginx php8.3-fpm`, then `tail /var/log/nginx/error.log` and `storage/logs/` |
| Routers are rejected or time out | Open the router under *NAS* → *Diagnostics*: see [Debugging a router](#debugging-a-router). |
| Lost the administrator password | Another superadmin can reset it under *Settings → Users*. Or on the server, run `sudo radiusone-root-artisan radiusone:reset-password admin`, using your login in place of `admin`. Leave the login out to list them, and add `--reset-2fa` if the authenticator phone is lost too. |
| *Check for updates* says GitHub could not be reached | The server needs HTTPS access to `api.github.com` and `github.com`. Test with `sudo radiusone-update --check`. |
| Scheduled jobs do not run | `cat /etc/cron.d/radiusone` and `tail /var/log/radiusone/scheduler.log`; *Monitoring* shows when each job last ran. |
