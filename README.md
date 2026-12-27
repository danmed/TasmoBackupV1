# TasmoBackupV1
Backup the configs of all your Tasmota devices

# Latest Changes
* a backup that fails says why, on the page and in the log
* the browser keeps the order of the lists again
* a search that adds devices by itself lists what it found, and which ones have a new address
* a scan sends the device password only to something that asks for it like a tasmota or an openbeken, it went to every address before
* every language works without an installed locale and without the gettext extension
* new interface for 2.0, made for phones too, light and dark, one page per device
* new small image with alpine and php 8.5, no 32-bit arm and i386, see Upgrading to 2.0 below
* works with only ipv4, only ipv6 or both, as any user, read only, and in kubernetes
* all 28 languages are on
* add a device by its address or name, ipv6 too
* back up the led maps and palettes of wled, the files, flags and channel types of openbeken, and more files of tasmota32
* fix tasmota 16.1 and wled 16.1 refusing devices that are listed by a full dns name
* an openbeken restore brings the startup command back and reboots the device
* fix restores with berry scripts always failing on tasmota 9.3 to 13.3
* the firmware upgrade link of a tasmota opens the upgrade page, it used to start the upgrade
* fix saving and backing up while a run over all devices is going, it said database is locked
* fix security problems reported by Michael Geiger, scripts in device names, backup files outside the backup folder, passwords sent to any address from mqtt
* stop serving the data directory and block posts from other web sites
* mqtt discovery only contacts private and link-local addresses, add a setting to allow public ones
* add ipv6 device addresses
* remove google analytics
* fix delete, edit and backup acting on the wrong device when two share an ip
* fix wled backups of 0.13.0 and 0.13.1, and empty answers stored as good backups
* fix ip scan missing tasmota before 5.10.0
* add openbeken support, discovered by scan and backed up via its own api
* backup and restore tasmota32 berry scripts alongside the config
* add checkboxes with select-all for bulk delete, download and send-command
* bulk download produces one zip holding the latest backup of each device
* add backup locking, a locked backup is never deleted until unlocked
* scheduled pruning skips locked backups
* add debug logging setting, logs http, mqtt, scan, backup and restore
* fix downloads always named .dmp, now follows the stored file type
* fix duplicate devices created when a device's ip changed (now matched by mac, then hostname, then ip)
* add hostname column, toggle it like the mac column
* fix failed backups being reported as successful (and pruning good backups afterward)
* fix scheduled backups doing nothing until backup-all min hours had been saved once
* fix dark mode settings/lock icons not showing
* restore now reports success or failure instead of no feedback
* fix restore silently failing on tasmota v15.5+ (referer check now enforced by default)
* verified compatible with tasmota v13/v14/v15 http and mqtt api
* add multi-language interface, auto-detects from browser
* add docker buildx build option, cross builds without qemu binaries
* add automated test suite, see Development below
* fixup sorting/datatables
* fixed restores
* added wled backups
* fix zero size backup bug
* Add referer for tasmota new security feature
* fixed mqtt overscanning
* changed backup downloads to use device name, version, and date
* added alert if device isn't getting backed up visually
* fixed sorting on ip and version
* fix bug when doing mqtt scanning
* tasmota 9.0 status change
* recording mac addresses

# Features
* Add single devices
* Discover devices
* Backup single devices
* Backup all devices
* Remove devices
* Download individual backups
* Bulk select devices or backups to delete, download or lock
* Send a console command to several devices at once
* Lock a backup so it is never deleted, by hand or by the scheduled prune
* No duplicates (matched by Mac, then Hostname, then IP)
* Optional Hostname column
* Multi-language interface
* Optional debug logging to the container log

# WLED
A backup of a WLED is a zip with its `cfg.json` and `presets.json`, its LED maps
and palettes, and the files for infrared, ESP-NOW and 433 MHz remotes. Pictures
stay out of it, they are large. A restore sends `cfg.json` last, because the
device reboots after that one. When the other files leave no room for it, the
restore fails and the device keeps its config.

A WLED with a settings PIN refuses a restore. Save the PIN as Settings PIN on the
page of the device, and TasmoBackup opens it with that. A backup locks it again
at the end. Only four digits are ever sent as a PIN. Without it a backup of a
locked WLED still has the config, the presets, the maps and the palettes. The log
says what is missing.

The limited mqtt support in wled means there is no way to automatically scan, so
only ip scanning is supported.

# OpenBeken
OpenBeken has no settings dump to download, so the backup is built from its own
api. It has the roles and channels of the pins, the channel types, the startup
command, the short name and the flags 0 to 31. With files on its LittleFS, such
as `autoexec.bat`, the backup is a zip that holds all this as `backup.json` and
the files under `files/`. Without them it is the json alone. The log says what
had to stay out, such as a file with a space in its name.

A restore puts all this back and reboots the device, the startup command runs
when it starts. The backup does not have

* the Wi-Fi and MQTT setup, whose passwords no device gives away
* the start values of the channels, which switch a relay on or off at power on
* the long name, the flags from 32 on and the second channel of a pin

Enter those again on a device that was reset. The device does not mark a
backslash in its startup command, so `\n` typed as two characters comes back as a
line break, and up to 1.18.10 `\"` comes back as a plain quote.

Discovery is by ip scan, the same as WLED.

# Files of a Tasmota32
An esp32 running Tasmota has a filesystem, and what is on it is not in the config
dump. When a device has any of these files, the backup is a zip with `config.dmp`
and a `files/` directory. Otherwise it is a plain `.dmp`, as on most esp8266.

* Berry scripts and apps, `.be`, `.bec` and `.tapp`
* `autoexec.bat` and `config.sys`
* `display.ini`, `display.bat` and `pages.jsonl`
* `sml_meter.def` and `modbus.json`
* `_persist.json`, `_matter_device.json` and `_matter_fabrics.json`

Files in folders are left out, because a restore only writes to the main folder.
Logs, the private key for TLS and the apps of the Extension Manager are left out.
A restore uploads the files first and the config last, so they are in place when
the device reboots. `_matter_fabrics.json` is who the device is in Matter. Restore
such a backup to the same device and not to a second one.

Settings > Advanced > Include device files turns the files off for all three
kinds of devices.


# Install via Hass.io aka HomeAssistant Supervisor
Go into home assisant, then the supervisor
Click on the Add-On Store
paste in http://github.com/danmed/TasmoBackupV1 into the Add new repository
via url box, and click add
Scroll down near the bottom and locate TasmoBackup

More info at: https://www.home-assistant.io/hassio/installing_third_party_addons/

The add-on runs on amd64 and aarch64. Version 1.09 is the last one for armv7,
armhf and i386.

# Install via Docker-compose
```yaml
services:
    tasmobackup:
        image: danmed/tasmobackupv1
        container_name: TasmoBackup
        restart: unless-stopped
        ports:
            - '8259:80'
        volumes:
            - ./data:/var/www/html/data
        environment:
            - DBTYPE=sqlite
            # sqlite needs the data/ in front of the name
            - DBNAME=data/tasmobackup
            # Optional
            #- TZ=America/New_York
            # The owner of the files in ./data, 82:82 when not set
            #- PUID=1000
            #- PGID=1000
```

[examples/docker-compose.mysql.yml](examples/docker-compose.mysql.yml) adds a
MySQL server.

# Docker Run

SQLITE:
```
docker run -d -p 8259:80 -v ./data:/var/www/html/data -e DBTYPE=sqlite -e DBNAME=data/tasmobackup --name TasmoBackup danmed/tasmobackupv1
```
Note : pay attention to the difference's between the sqlite and mysql database names.

MYSQL:
```
docker run -d -p 8259:80 -v ./data:/var/www/html/data -e DBTYPE=mysql -e MYSQL_SERVER=192.0.2.10 -e MYSQL_USERNAME=root -e MYSQL_PASSWORD=password -e DBNAME=tasmobackup --name TasmoBackup danmed/tasmobackupv1
```

# Unraid
Copy [examples/unraid.xml](examples/unraid.xml) to
`/boot/config/plugins/dockerMan/templates-user/my-TasmoBackup.xml` and pick it
under Docker, Add Container, Template. It sets PUID 99 and PGID 100, so the
backups belong to nobody:users like the rest of appdata.

# Kubernetes
```
kubectl apply -f examples/kubernetes.yaml
```
[The example](examples/kubernetes.yaml) runs as uid 82 with a read only root
file system and no capabilities. Keep it at one replica with sqlite.

# Container settings

| Variable | Default | |
|---|---|---|
| `DBTYPE` | `sqlite` | `sqlite` or `mysql` |
| `DBNAME` | `data/tasmobackup` | The sqlite file without `.sqlite3`, or the name of the mysql database |
| `MYSQL_SERVER` | | A name or an address, IPv4 or IPv6. Another port goes behind it, `db.example.org;port=3307` |
| `MYSQL_USERNAME`, `MYSQL_PASSWORD` | | |
| `TZ` | `UTC` | Such as `Europe/Berlin` |
| `PUID`, `PGID` | `82`, `82` | Who the app runs as and who owns the files in the data folder |
| `HTTP_PORT` | `80` | The port inside the container |

The container writes these into `data/config.inc.php` on its first start, as
references to the variables. A config that is already there wins over them, and
the log says so when the two differ. In Home Assistant the add-on options win.

The container starts as root to set the owner of the data folder, then
everything runs as PUID. To start without root, use `--user` with the uid that
owns the folder. With `--read-only` add `--tmpfs /tmp`.

It needs no particular IP version. It listens on IPv4 and IPv6, or on the one
the network has. When a name has an address of each kind and only one of them
works, it finds that one.

`/health.php` answers 200, or 503 while the database is away. Docker's health
check uses it.

# Upgrading to 2.0
Start the new version on your data folder or your MySQL database. It works from
any 1.x version, and the first start brings the database up to date.

* Before it changes a sqlite file it saves a copy next to it, as
  `tasmobackup-schema0-<date>.sqlite3`. To go back to 1.x, stop the container,
  put that copy back under its old name and start the old version.
* For MySQL make a dump yourself first.
* There is no image for 32-bit arm and i386 any more. Stay on 1.09 there.
* The `NGINX_*` variables do nothing now, there is no nginx in the image.

# Install via Raw PHP
You need PHP 8.0 or newer with the extensions curl, intl, zip and pdo_sqlite, or
pdo_mysql for a mysql database.

```
git clone https://github.com/danmed/TasmoBackupV1
cd TasmoBackupV1
mkdir data
chown www-data data
cp config.inc.php.example data/config.inc.php
for po in locale/*/LC_MESSAGES/*.po; do msgfmt -o "${po%.po}.mo" "$po"; done
```

The last line makes the languages, run it again after an update. msgfmt is in
the gettext package. Without it every page is in English.

Edit data/config.inc.php if you wish to change to using mysql database
instead of sqlite.
Make sure the data directory is owned by the user php runs as, or it will
not be able to save your backups or create/update the sqlite file

The data directory must not be reachable from the browser. Apache reads
that from the .htaccess file when AllowOverride permits it. It closes every
address with /data/ in it, so TasmoBackup itself cannot be in a folder below
one of that name. For nginx add

```
location ^~ /data/ { deny all; }
location ^~ /tests/ { deny all; }
```

The first page you open creates the database, and upgrades it when you change
versions. `php upgrade.php` does the same from the command line.

# Security
TasmoBackup has no login of its own. Anyone who can open the web port can read
the device passwords and restore configs, so keep the port off the internet. In
Home Assistant leave the port unset and open it from the sidebar.

Behind a proxy with a login, Settings > Advanced > Access can refuse everybody
who does not come through it. Both rules are off until you turn them on.

* Only allow these addresses takes the address of the proxy or a network. Open
  the settings through the proxy and its address is filled in already. The field
  stays empty when the proxy sends no `X-Forwarded-For` header. A proxy in a
  container can get another address when it restarts, so give it a fixed one or
  enter its network. If Docker shows its own gateway for every visitor, this rule
  cannot tell them apart.
* Only allow requests with a header takes one that your proxy adds. Open the
  settings through the proxy, pick the header and shorten its value to the part
  that stays the same after an update. For the sidebar of Home Assistant pick
  "Home Assistant, any version". Whoever reaches the port without the proxy can
  send the same header, so use the address too. Without a value the header only
  has to be there. What it says now is shown in gray, that can be about you or
  this page only.
* Only allow these user groups comes with that Home Assistant choice, when
  Home Assistant says in which groups you are. That is since Supervisor
  2026.10.4. Administrators are in `system-admin`.

The rules count for backupall.php too. When cron on your own web server opens it
with curl, use `php backupall.php --scheduled` there.

A rule that would refuse your own request is not saved. When the proxy changes
later and you are locked out, put `$AccessOff = true;` right below the first line
of data/config.inc.php, correct the rules and remove the line again. The Home Assistant app has the
option Switch off the access rules for that. `/health.php` always answers.

MQTT discovery trusts the broker. Anyone who can publish to it can name an
address, and with Add new devices automatically on, TasmoBackup sends the default
Tasmota password there. Only private and link-local addresses are contacted
unless you allow public ones in the settings. Give the broker a login, and TLS if
your devices can do it.

# Scheduled Backups
* The container and the Home Assistant add-on do this by themselves, 8 minutes past every hour. A device gets a new backup when its last one is older than Back up every in the settings.
* On your own web server, schedule `php backupall.php --scheduled` in cron, or open backupall.php with your chosen means (nodered, curl, scheduled tasks etc). The access rules in the settings refuse the second way unless it comes through your proxy

# HTTP or MQTT
Settings > Backups > Backup methods has the ways to a device in their order. The
first one that is on and works is used, the next one when it fails. A restore
does the same.

* HTTP asks the device itself. It gets the settings, and the scripts and other
  files with them. WLED and OpenBeken only have this one.
* MQTT asks a Tasmota through your broker, for the same settings. It needs
  Tasmota 9.5 or newer and not the minimal build. Files stay out of it. With HTTP
  on they still come from the device. When that fails, a device that had files
  before is shown as backed up without them, and its newest backup that has them
  stays, whatever Keep at most says.

MQTT is off until you turn it on. The settings of a Tasmota have your Wi-Fi
password and all others in them, and everybody who may read the topics of the
devices on the broker can see them. The firmware also wants its MQTT password in
the message that starts a transfer. TasmoBackup sends the one under Password of
the devices, or its own when that is empty.

With only MQTT on, TasmoBackup finds, adds, backs up and restores a Tasmota
without its web server. The page lists the devices that cannot use a method. One
that has no topic yet gets it from its next backup or from a search over MQTT.
Give every device a topic of its own. When two answer on the same one,
TasmoBackup backs up and restores neither of them over MQTT.

A backup that fails says why on the page, and for Back up all and the scheduled
ones in the log:

* `no answer to STATUS` means that nothing came back on the topic. Look at
  `Status 6` in the console of the device, it has to be on the same broker, and at
  `FullTopic`. A layout of your own goes into Settings > Advanced > MQTT topic
  format as well.
* `the device has another MQTT password` wants the one of the device under
  Password of the devices.
* `Error 5` comes from a Tasmota that finds one of its group topics in its own
  topic, like `tasmota` in `tasmota_1234`. Give it another group topic.

A Tasmota in a WireGuard VPN needs nothing of its own here. Add an ESP32 with its
VPN address, when the machine with TasmoBackup is in the VPN too. The web server
of an ESP8266 does not answer while its VPN is up, use MQTT there.

# Devices with a new address
A backup looks at the MAC address, the hostname and the name of the device that
answers, not only at its address. When a device turns up at the old address of
another one, the next run over all devices backs it up there and saves the new
address. It does not look there when MQTT is the first method and the files are
off. A scan and MQTT discovery find it anywhere.

After you replace a board, switch it on, then change the address with Edit or
restore a backup to it. TasmoBackup asks the board who it is and goes on with
the same list of backups. Without that it refuses the backup and says that a
device that is not in the list answers.

# Screenshots

![The device list](https://raw.githubusercontent.com/danmed/TasmoBackupV1/master/docs/list.png)
![The page of a device, dark](https://raw.githubusercontent.com/danmed/TasmoBackupV1/master/docs/device.png)
![The device list on a phone](https://raw.githubusercontent.com/danmed/TasmoBackupV1/master/docs/phone.png)

# Development
`make help` lists all commands. They need docker 28 or newer with buildx, bash,
git and curl on Linux.

## Tests

    make build            the image for your machine, the next three test it
    make test-image       in docker networks of its own, about 80 seconds:
                          IPv4 and IPv6 setups, upgrades from old releases,
                          start modes, what the web server hands out
    make test-ui          the interface in Chrome, every language on five widths,
                          needs Chrome and node 22 or newer
    make test-kubernetes  examples/kubernetes.yaml on local clusters, needs kind
                          and kubectl
    make test             the PHP tests, on PHP 8.5. PHP=8.0 picks another one
    make test-live        read only checks against real devices on your network,
                          nothing is written or restored, see tests/test_live.php

GitHub runs all but the last one for every push, the image tests on amd64 and
arm64. In a fork, turn the workflows on in its Actions tab first.

## Releases
1. Raise the version in `HA_addon/config.yaml`, write what is new into
   `changelog.log` and `HA_addon/CHANGELOG.md`, and commit.
2. Push the branch to your fork and wait for the tests.
3. Tag the commit with the same version, such as `git tag 2.00.00`, and run
   `make release`. It needs the GitHub command line, `gh`, with your login.
   * It pushes the tag to origin, your fork, and stops when the tag differs from
     the version in `HA_addon/config.yaml`.
   * GitHub tests it and publishes the images under the names of your fork, on
     Docker Hub and ghcr.io. Try them.
   * Approve the production job on the Actions page. It copies the same images to
     `danmed/tasmobackupv1` on Docker Hub.
   * Then `make release` opens the pull request. You can stop it while it waits
     and run it again later.
4. Merge the pull request with "Create a merge commit". Home Assistant offers the
   new version from then on. GitHub builds and tests it there once more and
   publishes to `ghcr.io/danmed/tasmobackupv1`. That package is private until the
   owner of the repository changes it.
5. `git push upstream 2.00.00` puts the tag there too.

Home Assistant offers the version that is on the master branch, so do not merge a
raised version in any other way. It would come before its image.

If a test only failed by chance, run the failed jobs again on the Actions page,
and `make release` after it. If the version itself is wrong and you have not
approved it, reject the production job, take the tag back with
`git push origin :refs/tags/2.00.00 :refs/heads/release-2.00.00` and
`git tag -d 2.00.00`, and start again with the fix. After the approval, raise the
version instead.

Your fork needs this once, in its settings:

* Workflows turned on, in the Actions tab.
* Under Secrets and variables, Actions: the variable `DOCKERHUB_USERNAME` and the
  secret `DOCKERHUB_TOKEN`, an access token that can read and write. The account
  has to be a collaborator of `danmed/tasmobackupv1`.
* Under Environments: one called `production` with you as the required reviewer.
  Without a reviewer nothing waits for you.

`make publish` builds on your own machine instead and pushes to
`danmed/tasmobackupv1`.

# Translations

The interface is translated with gettext. Catalogues live in
`locale/<lang>/LC_MESSAGES/tasmobackup.po`, one directory per language,
using the same language codes Home Assistant uses.

Pick a language in Settings, or leave it on `Automatic (browser)` and
it follows the browser's `Accept-Language`. Anything not translated
falls back to English, so a partial catalogue is perfectly usable.

## Helping translate

Every language started as a machine translation. If something reads wrong in
yours, please open an issue or correct it. Open the `.po` file in
[Poedit](https://poedit.net/) or any gettext editor and change the entry.
Entries marked **fuzzy** stay in English until somebody confirms them.

You never need to touch PHP to add or finish a language.

For a language that does not exist yet, copy `locale/tasmobackup.pot`
to `locale/<lang>/LC_MESSAGES/tasmobackup.po` and translate from there.

## For developers

    make pot        refresh locale/tasmobackup.pot from the source
    make update-po  merge new and changed strings into every catalogue
    make mo         compile catalogues for a local, non docker run

The docker image compiles the catalogues during the build, so a normal
install needs none of the above. Wrap new user facing strings in `t()`,
or `tn()` when they count something, and run `make update-po`. `make test`
fails when a string is missing in the template.

# To-Do
* Parse backup configs

# Support
[![ko-fi](https://www.ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/E1E21J93T)
