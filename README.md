# TasmoBackupV1
Backup the configs of all your Tasmota devices

# Latest Changes
* new interface for 2.0, made for phones too, light and dark, one page per device
* new small image with alpine and php 8.5, no 32-bit arm and i386, see Upgrading to 2.0 below
* works with only ipv4, only ipv6 or both, as any user, read only, and in kubernetes
* all 28 languages are on
* add a device by its address or name, ipv6 too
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
Backups of wled are done via downloading the cfg.json and presets.json and putting them in a zip file.
the limited mqtt support in wled means there is no way to automatically scan, so only ip scanning is supported

# OpenBeken
OpenBeken has no settings dump to download, so the backup is built from its own
api rather than anything Tasmota shaped. It records the gpio layout that makes
the device work (`/api/pins` roles and channels) plus the startup command and
the identity fields from `/api/info`, written out as json. A restore posts the
roles, channels and startup command back to `/api/pins`, which OpenBeken applies
immediately without a reboot. Discovery is by ip scan, the same as WLED.

# Tasmota32 Berry scripts
An esp32 running Tasmota has a filesystem, and anything on it (`autoexec.be` and
whatever it pulls in) is part of how the device behaves but is not in the config
dump. When a device has `.be` files the backup becomes a zip holding `config.dmp`
plus a `files/` directory with the scripts, otherwise it stays a plain `.dmp`
exactly as before, so esp8266 devices and every existing backup are unaffected.
A restore uploads the scripts first and the config last, so the scripts are
already in place when the device reboots and runs `autoexec.be`. Turn it off
with Settings > Advanced > Include Berry scripts.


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
You need PHP 8.0 or newer with the extensions curl, gettext, intl, zip and
pdo_sqlite, or pdo_mysql for a mysql database.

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
that from the .htaccess file when AllowOverride permits it. For nginx add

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

MQTT discovery trusts the broker. Anyone who can publish to it can name an
address, and with Add new devices automatically on, TasmoBackup sends the default
Tasmota password there. Only private and link-local addresses are contacted
unless you allow public ones in the settings. Give the broker a login, and TLS if
your devices can do it.

# Scheduled Backups
* The container and the Home Assistant add-on do this by themselves, 8 minutes past every hour. A device gets a new backup when its last one is older than Back up every in the settings.
* On your own web server, schedule `php backupall.php --scheduled` in cron, or open backupall.php with your chosen means (nodered, curl, scheduled tasks etc)

# Devices with a new address
A backup looks at the MAC address, the hostname and the name of the device that
answers, not only at its address. When a device turns up at the old address of
another one, the next run over all devices backs it up there and saves the new
address. A scan and MQTT discovery find it anywhere else.

After you replace a board, switch it on, then change the address with Edit or
restore a backup to it. TasmoBackup asks the board who it is and goes on with
the same list of backups. Without that it refuses the backup and says that a
device that is not in the list answers.

# Screenshots

![The device list](https://raw.githubusercontent.com/danmed/TasmoBackupV1/master/docs/list.png)
![The page of a device, dark](https://raw.githubusercontent.com/danmed/TasmoBackupV1/master/docs/device.png)
![The device list on a phone](https://raw.githubusercontent.com/danmed/TasmoBackupV1/master/docs/phone.png)

# Development

## Tests

    make test        the offline test suite, runs in the same php image the container ships
    make test-live    read only checks against real devices on your network, nothing is
                       written or restored, see tests/test_live.php for TB_LIVE_RANGE /
                       TB_LIVE_DEVICE
    tests/image/run.sh <image>
                     tests of a built image in its own docker networks, about
                     80 seconds: IPv4 and IPv6 setups, upgrades from
                     old releases, start modes, what the web server hands out
    tests/ui/run.sh <image>
                     the interface in Chrome, every language on a desktop
                     and on a phone
    tests/image/kubernetes.sh <image> [ipv4|ipv6|dual]
                     examples/kubernetes.yaml on a local cluster, needs kind

## Building

    make build     cross builds with qemu-user-static, the original method
    make buildx    cross builds with docker buildx --platform, no qemu binaries needed

Both produce the same per-architecture images and tags, see the Makefile
and hooks/ for details.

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
or `tn()` when they count something, and run `make pot`. `make test`
fails if the template has drifted from the source.

# To-Do
* Parse backup configs

# Support
[![ko-fi](https://www.ko-fi.com/img/githubbutton_sm.svg)](https://ko-fi.com/E1E21J93T)
