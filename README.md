# Photos Connector — Server App

The server-side source, release preparation and issue tracker are maintained in
the [Photos Connector server repository](https://github.com/frake65/photos-connector-server).

App-ID: `apple_photos_connector`, Version 0.9.5 laut `appinfo/info.xml`. PHP ab 8.2; die App-Metadaten deklarieren ausschließlich Nextcloud 35. Die separate macOS-App **Photos Connector** ist erforderlich und wird nicht über den Nextcloud App Store verteilt. Original-Uploads, Inventory-v2 mit serverseitiger Idempotenz und additive Album-Synchronisation sind implementiert. Der kontrollierte 100-Asset-Test bleibt wegen `InventoryCore.UploadError code=8` vor nachweisbarem Inventory-Transport offen.

## macOS-App / macOS app

Die macOS-App **Photos Connector** (Universal für Apple Silicon und Intel, macOS 14 oder neuer, von Apple notarisiert) gibt es im Download-Repository:

**[Neueste Version herunterladen](https://github.com/frake65/photos-connector-releases/releases/latest)** (derzeit 1.1.11)

1. Die Datei `Photos-Connector-<Version>-macos-universal.zip` herunterladen und per Doppelklick entpacken.
2. **Photos Connector.app** in den Ordner **Programme** ziehen.
3. App starten und mit der Nextcloud-Instanz verbinden, auf der diese Server-App aktiviert ist.

Mit Homebrew: `brew trust frake65/tap && brew install --cask frake65/tap/photos-connector`

Ab App-Version 1.1.11 sprechen Mac- und iOS-Client nur noch Inventar v2; dafür ist diese Server-App ab 0.8.8 nötig.

English: Download the latest ZIP from [photos-connector-releases](https://github.com/frake65/photos-connector-releases/releases/latest), unzip it, drag **Photos Connector.app** into your **Applications** folder and launch it, or install it with `brew trust frake65/tap && brew install --cask frake65/tap/photos-connector`. The app is notarized by Apple and runs natively on Apple Silicon and Intel Macs (macOS 14 or later).

## Frische Serverinstallation

Voraussetzung für die beschriebenen Tests ist eine frische Nextcloud-Testinstanz ohne APC-Daten. Die additive Content-Identity-Migration unterstützt bestehende Installationen ab dem APC-Basisschema, übernimmt dabei aber ausschließlich bestätigte APC-Uploads; sie hasht keine Altdateien und ändert kein Inventar-Matching. Dies beschreibt den Test-Ausgangszustand; es ist keine Anleitung zum Löschen vorhandener Nextcloud-Dateien.

Den Inhalt dieses Verzeichnisses unter `<nextcloud>/custom_apps/apple_photos_connector/` ablegen (der installierte Ordner muss der App-ID entsprechen), anschließend als Nextcloud-Webserverbenutzer ausführen:

```sh
php occ app:enable apple_photos_connector
php occ app:list
```

Bei der Installation legt Nextcloud die Connector-Tabellen und Indizes mit dem konfigurierten Tabellenpräfix an. Source-Registrierung, Inventar, Uploads und Album-Zuordnungen beginnen leer. Die App benötigt keine Composer-Pakete im Produktivbetrieb; Nextcloud übernimmt das Autoloading des Namespace `OCA\ApplePhotosConnector`.

## Endpunkte

`new` bedeutet „ohne bestätigten Upload“. Das Inventar liefert dafür Upload-Aufträge; bestätigte Dateien werden als `known` erkannt. Den aktuellen Client mit der frisch installierten Server-App verwenden. Details: [Upload-Protokoll](protocol/uploads.md).

Die Statusantwort weist `protocols.inventory: 2` aus. Kompatible Clients senden
Inventare an `POST /index.php/apps/apple_photos_connector/api/v2/inventory`
mit einem stabilen UUID-`Idempotency-Key`. Ein identischer Request mit
demselben Schlüssel gibt das gespeicherte Ergebnis zurück; ein anderer Inhalt
unter demselben Schlüssel wird abgewiesen. Mac- und iOS-Client verwenden
ausschließlich v2.

`POST /index.php/apps/apple_photos_connector/api/v1/inventory` ist
abgekündigt. Er funktioniert vorerst unverändert, antwortet aber mit den
Headern `Deprecation: @1797811200` (21.12.2026) und
`Link: <…/api/v2/inventory>; rel="successor-version"` und wird in einer
späteren Version entfernt.

Request, Antwort, Authentifizierung, Run-Lebenszyklus und Identitätsregeln stehen in [protocol/README.md](protocol/README.md); dort liegen die JSON-Schemas für Request, Erfolg und Controller-Fehler.

```sh
curl --user 'NEXTCLOUD_USER' \
  --header 'Content-Type: application/json' \
  --data-binary @inventory.json \
  'https://cloud.example/index.php/apps/apple_photos_connector/api/v2/inventory'
```

Curl fragt das App-Passwort interaktiv ab. Sources und Assets werden durch den authentifizierten Benutzer isoliert. Der Source-Name kann bei weiteren Läufen aktualisiert werden; die Source-UUID bleibt die logische Identität.

## Aufbau

- `lib/Migration`: persistente Tabellen und Indizes; Source-UUID pro Benutzer eindeutig.
- `lib/Db/InventoryRepository`: Nextcloud-QueryBuilder und Transaktionen.
- `lib/Db/ContentIdentityRepository`: benutzergebundener Index bestätigter SHA-256-/Bytegrößen-Nachweise; nicht in `new`/`known` eingebunden.
- `lib/Service/AssetIdentity`: bevorzugte Cloud-Identität und vorläufiger lokaler Fallback.
- `lib/Db/ImportRun`: zufällige Run-UUID und initialer Audit-Datensatz.
- `lib/Service/InventoryValidator`: Validierung vor Source-/Asset-Änderungen.
- `lib/Service/InventoryService`: Registrierung, `new`/`known`-Verarbeitung und transaktionaler Run-Abschluss.
- `lib/Controller`: authentifizierter JSON-Endpoint.
- `lib/Service/UploadService`: benutzergebundene Upload-Bestätigung und atomare Zähler.
- `lib/Service/UploadedFileLocator`: tatsächliche Datei-ID aus dem Benutzerdateisystem.

Für den Prototyp wird das bestehende Inventar einer Source einmal pro Lauf gelesen und im Speicher indiziert. SHA-256 verifiziert reservierte Uploads und wird nach erfolgreicher Bestätigung zusätzlich als benutzerspezifische Content Identity gespeichert. Diese additive Tabelle wird noch nicht für Inventar- oder `new`/`known`-Matching verwendet. Gleiche Bytes führen weder zum Zusammenführen von Assets noch zu Löschungen.

Upload-Recovery verwendet dauerhaft gespeicherte Ziele. `POST /api/v1/uploads/prepare` reserviert bzw. prüft den Zielpfad anhand Byteanzahl und SHA-256. Derselbe Asset-Datensatz behält seinen Pfad über Runs und Client-Neustarts. Bestehende fremde Dateien werden übersprungen; unklare Prüfergebnisse führen zum Abbruch statt zu einem weiteren Dateinamen. Die Bestätigung prüft die tatsächlichen Bytes erneut. Details und Schemas im [Upload-Protokoll](protocol/uploads.md).

Beim Erzeugen eines Deployment-Archivs auf macOS müssen AppleDouble-Metadateien deaktiviert werden. Andernfalls können Dateien wie `._InventoryController.php` in die Nextcloud-App gelangen und als PHP-Klassen interpretiert werden. Beispiel:

```sh
sh build-package.sh
```

## Importierte Dateien prüfen und neu scannen

Unter **Verwaltungseinstellungen → Photos Connector** vergleicht die App die in
ihrer Datenbank erfassten Dateien aller Konten mit den tatsächlichen Dateien in
Nextcloud. Die Seite ist nur für Administratoren zugänglich. Keine der
Funktionen schreibt, verschiebt oder löscht eine Datei.

| Funktion | Was geprüft wird |
| --- | --- |
| Schnellprüfung | Vorhandensein und Größe laut Nextcloud-Dateiindex |
| Inhalt prüfen | zusätzlich SHA-256 der tatsächlichen Bytes |
| Neu scannen | Dateiindex vom Speicher auffrischen, Inhalt prüfen, veraltete Zuordnungen korrigieren |

| Status | Bedeutung |
| --- | --- |
| `ok` | Datei entspricht dem importierten Original (nach einer Schnellprüfung: vorhanden, Größe stimmt) |
| `outdated` | Original vorhanden, aber unter anderem Pfad oder anderer Datei-ID; „Neu scannen“ korrigiert das |
| `changed` | Inhalt weicht vom Original ab; wird nur gemeldet |
| `missing` | Datei fehlt oder liegt im Papierkorb; der nächste Import, der das Foto enthält, lädt sie erneut hoch |
| `error` | Prüfung nicht möglich, z. B. Datei gesperrt oder Speicher nicht verfügbar |
| `unchecked` / `not_uploaded` | noch nie geprüft / noch kein bestätigter Upload |
| `excluded` | Datei fehlt und wird auf Wunsch nicht wieder importiert |

Dieselben Funktionen stehen als occ-Kommandos bereit, empfohlen für große
Mediatheken und für cron:

```sh
php occ apple-photos-connector:files:status [--user USER] [--source UUID]
php occ apple-photos-connector:files:list --status problems [--limit 100] [--offset 0]
php occ apple-photos-connector:files:check [--full] [--user USER] [--status STATUS] [--asset ID]
php occ apple-photos-connector:files:rescan [--user USER] [--status STATUS] [--asset ID]
```

Alle kennen `--output json`. `--status problems` fasst `outdated`, `changed`,
`missing` und `error` zusammen. `files:check` und `files:rescan` enden mit
Exit-Code 1, wenn Probleme übrig bleiben.

Dateien, die direkt auf dem Speicher gelöscht oder ersetzt wurden, erkennt die
Schnellprüfung erst nach „Neu scannen“ oder `occ files:scan`. Ist der Speicher
eines Kontos nicht eingehängt, bleibt der Dateiindex unverändert.

### Fehlende Einträge bereinigen

Einträge mit Status `missing` bleiben dauerhaft in der Datenbank, bis sie neu
importiert oder bereinigt werden. **Bereinigen** entfernt sie samt
gespeicherter Albumzuordnungen, Upload-Aufträge und Upload-Ziele. Dateien werden
nie gelöscht.

```sh
php occ apple-photos-connector:files:cleanup --dry-run
php occ apple-photos-connector:files:cleanup [--user USER] [--source UUID] [--asset ID] [--include-trash] [--force]
php occ apple-photos-connector:files:cleanup --not-uploaded [--dry-run] [--user USER] [--source UUID] [--asset ID] [--force]
```

Jede Datei wird vorher neu gescannt. Einträge bleiben erhalten, wenn die Datei
wieder auftaucht, nicht erreichbar ist (zum Beispiel wegen eines nicht
verbundenen Speichers), im Papierkorb liegt (außer mit `--include-trash`) oder
wenn ein Import der letzten Stunde sie noch hochladen könnte.

Bereinigen verhindert keinen erneuten Import: Ist das Foto noch in der
Fotomediathek und Teil eines späteren Imports, wird es wieder hochgeladen, genau
wie ohne Bereinigung. Soll es dauerhaft wegbleiben, stattdessen **Nicht wieder
importieren** verwenden.

`--not-uploaded`, in der Oberfläche **Bereinigen** in der Liste „Nicht
hochgeladen“, entfernt stattdessen Einträge, deren Upload nie bestätigt wurde
und die seit 30 Tagen in keinem Import vorkamen. Liegt an einem für sie
reservierten Pfad doch eine Datei, bleibt der Eintrag erhalten.

### Nicht wieder importieren

Markiert fehlende Dateien, auch solche im Papierkorb, sodass spätere Importe das
Foto überspringen, obwohl es noch in der Fotomediathek ist. Mac- und iPhone-App
zeigen es dann als bereits vorhanden an.

```sh
php occ apple-photos-connector:files:exclude [--dry-run] [--user USER] [--source UUID] [--asset ID] [--force]
php occ apple-photos-connector:files:exclude --undo [--dry-run] [--user USER] [--source UUID] [--asset ID] [--force]
```

- Der Eintrag bleibt in der Datenbank, denn nur daran wird das Foto erkannt. Das
  Bereinigen lässt ihn stehen.
- Bei iCloud-Fotos gilt die Markierung für alle Geräte desselben Kontos, sonst
  nur für die jeweilige Mediathek.
- Sie endet mit `--undo` beziehungsweise **Import wieder erlauben** oder sobald
  eine Prüfung oder ein Import die Datei wiederfindet.
- Bereits bereinigte Einträge lassen sich nicht mehr markieren.

### Alben prüfen und reparieren

Der Reiter **Alben** vergleicht die übertragenen Apple-Alben mit Nextcloud
Photos (7.0.0 oder 8.0.0). Das Ergebnis wird bei jedem Aufruf neu ermittelt.

| Status | Bedeutung |
| --- | --- |
| `ok` | Alle importierten Fotos sind im zugeordneten Album |
| `incomplete` | Fotos fehlen im Album, oder ein Eintrag zeigt noch eine ersetzte Datei |
| `missing` | Das zugeordnete Nextcloud-Album existiert nicht mehr |
| `pending` | Das Anlegen wurde unterbrochen; wird nur gemeldet |
| `not_synced` | Übertragen, aber nie abgeglichen; kein Problem |

```sh
php occ apple-photos-connector:album:check [--user USER] [--source UUID] [--status STATUS] [--album ID]
php occ apple-photos-connector:album:repair --album ID | --status incomplete|missing|problems
```

Reparieren legt fehlende Alben neu an, ergänzt fehlende Fotos und ersetzt
veraltete Einträge. Eigene Fotos im Album bleiben unberührt. Nextcloud speichert
nicht, ob ein Album oder Foto absichtlich entfernt wurde, deshalb ist immer eine
Auswahl nötig. In Apple Fotos aus einem Album entfernte Bilder werden nicht
erkannt. Nach dem Verschieben oder Wiederherstellen von Dateien zuerst
`files:rescan` ausführen: Die Albumprüfung vergleicht mit den gespeicherten
Datei-IDs.

## Tests und statische Prüfungen

Ohne Nextcloud, mit PHP 8.2+ und PDO SQLite:

```sh
php tests/lint.php
php tests/run.php
```

Alternativ `composer lint` und `composer test`. Die Tests führen die echte Migration, das Repository und die Services gegen eine SQLite-In-Memory-Datenbank aus. `SQLiteHarness.php` bildet dafür nur die verwendete OCP-Schnittstelle nach. Dies prüft das Verhalten, ersetzt aber keinen Nextcloud-Integrationslauf und keinen Test der Datenbank-Sperren unter MySQL/PostgreSQL.

In einer separaten, installierten Nextcloud-Testinstanz mit aktivierter App:

```sh
NEXTCLOUD_ROOT=/path/to/nextcloud APC_TEST_DATABASE=disposable php tests/nextcloud.php
```

Dieser Lauf verwendet Nextclouds echten QueryBuilder und dieselben Inventarszenarien. Er erzeugt zufällig benannte Testbenutzer-Namespaces in den App-Tabellen; die Zeilen bleiben absichtlich in der wegwerfbaren Testdatenbank. Keine produktive Instanz verwenden.

## Paketierung / Packaging

Run `sh build-package.sh` from the repository root. The default
output is `.build/server/apple_photos_connector-0.9.5.tar.gz`, containing exactly
one `apple_photos_connector/` directory. The script stages only runtime folders,
README, composer metadata, LICENSE and CHANGELOG; tests and tooling are excluded.
It strips macOS archive metadata. No signing or upload occurs.

`sh check-package.sh STAGING_PARENT [INFO_XSD]` validates the entire
staging parent. PHP DOM/libxml is required (no Composer dependencies). Set
`INFO_XSD=/path/to/info.xsd` when building to validate against the official schema.

Die zwei OCC-Testcommands sind nicht mehr öffentlich registriert. Ihre Klassen
bleiben für Entwicklung und Tests erhalten. Administratoren können weiterhin
`apple-photos-connector:album:sync` verwenden.

The package is licensed under AGPL-3.0-or-later; LICENSE contains the unmodified
GNU AGPL version 3 text. The app icon is provided as `img/app.svg`.

Run-Tests prüfen neue, bekannte und leere Inventare, separate Runs, Benutzertrennung sowie Rollback bei Fehlern während des Abschlusses. Weitere Fehlerproben decken fehlgeschlagene Run-Anlage, ausgefallene Fehlerprotokollierung und verlorene Commit-Bestätigung ab. Die dabei absichtlich ausgelöste Meldung `failed to finalize import run` ist erwartete Testausgabe.

Upload-Tests prüfen Aufträge, Retry nach Fehler, idempotente Bestätigung, Benutzer-/Pfadgrenzen und erhaltene Dateien bei leeren Folgescans. Der Datei-Locator ist dabei ein Testdouble; echte WebDAV-/Nextcloud-Dateisystemintegration ist nicht Teil dieses lokalen Tests. Die Identitätstests verwenden zwischen Scans bestätigte Dateireferenzen als Fixtures, damit sie weiterhin die unveränderte Apple-Identitätslogik prüfen.

Prüfstand für Version 0.9.0: Die PHP-Syntaxprüfung für 59 Dateien,
die eigenständigen SQLite-Tests sowie die Paket- und Laufzeitprüfungen sind
bestanden. Die Metadaten wurden gegen die offizielle Nextcloud-`info.xsd`
geprüft. Die Migration und Integration wurden auf der entbehrlichen
Nextcloud-35-Testinstanz geprüft; parallele PostgreSQL-Idempotenz und die
Inventory-v2-HTTP-Wiederholung wurden ebenfalls geprüft. Im macOS-E2E-Test
wurden Upload, Albumabgleich und eine Wiederholung ohne neue Upload-Tickets
bestätigt. Die für 0.9.0 deklarierte Nextcloud-Spanne 34–35 war keine
vollständig getestete Versionsmatrix. Version 0.9.1 deklariert deshalb nur
Nextcloud 35. Der 0.9.1-Kandidat wurde auf Nextcloud 35.0.2 RC2 mit Photos
8.0.0 installiert und mit `occ integrity:check-app` geprüft. Eine Nextcloud-34-
Instanz stand für diese Freigabe nicht zur Verfügung.

## Release 0.9.1 verification

The 0.9.1 release candidate is prepared from the `0.9.1` metadata in
`appinfo/info.xml`. The local PHP, standalone SQLite, package and extracted
runtime checks passed. The signed candidate was enabled and checked on
Nextcloud 35.0.2 RC2 with Photos 8.0.0; the test instance was restored to 0.9.0
afterward. Version 0.9.1 declares Nextcloud 35 only. A Nextcloud 34 instance
was not available for this release. To repeat the local checks, run:

```sh
php tests/lint.php
php tests/run.php
sh build-package.sh
php tests/package.php <extracted-staging-parent>
php tests/package-runtime.php <extracted-staging-parent>
git diff --check
```

The package must contain exactly one `apple_photos_connector/` directory and
must not contain tests, development tools, build products, AppleDouble files,
or private keys. The unsigned package intentionally has no
`appinfo/signature.json`; that file is added only by the official Nextcloud
signing step using the issued app certificate.


## API und Alben

Alle Pfade liegen unter `/index.php/apps/apple_photos_connector/api/v1` und erfordern HTTP Basic Authentication mit Nextcloud-Benutzer und App-Passwort. POST-Aufrufe als JSON senden.

| Methode | Pfad | Aufgabe |
| --- | --- | --- |
| GET | `/status` | Verbindung und Anmeldung prüfen |
| POST | `/inventory` | Source und Assets inventarisieren, Upload-Aufträge erhalten |
| POST | `/uploads/prepare` | Ziel reservieren und vorhandenen Inhalt prüfen |
| POST | `/uploads/complete` | Upload bestätigen oder Fehler melden |
| POST | `/albums/inventory` | Album-Metadaten und Mitgliedschaften speichern |
| POST | `/albums/sync` | Gespeicherte Alben mit Nextcloud Photos abgleichen |

Die Source muss vor dem Album-Inventar registriert sein. Der Abgleich nutzt die Photos-Mapper über `NextcloudAlbumAdapter`. Dieser akzeptiert Photos 7.0.0 und 8.0.0 und prüft die benötigten Mapper-Methoden; andere Versionen werden abgewiesen. Ordner werden übersprungen. Mitgliedschaften werden nur für importierte Assets ergänzt. Namen sind keine Schlüssel. Details und Antwortfelder stehen im [Protokoll](protocol/README.md).

## Aktuelles Datenmodell und Fresh-Install-Grenze

Das Basisschema wird durch die Fresh-Install-Migration angelegt. Die additive Content-Identity-Migration ergänzt zwei Tabellen und übernimmt ausschließlich SHA-256-/Bytegrößen-Werte von APC-Upload-Targets, die über ein `uploaded`-Ticket bestätigt wurden. Der Backfill liest keine Nextcloud-Dateien erneut. Reservierungen, fehlgeschlagene und nicht bestätigte Ziele werden ausgelassen.

Das Datenmodell umfasst Sources, Assets, Import-Runs, Upload-Aufträge, mehrere historisierte Upload-Ziele pro Asset, Album-Inventar, Mitgliedschaften, Photos-Zuordnungen und den benutzerspezifischen Content-Index samt Target-Belegen. `current_upload_target_id` ist die alleinige aktuelle Dateizuordnung. Ein Retargeting darf nur bei serverseitig erlaubtem Wiederherstellungsfall erfolgen; das alte Ziel bleibt als Historie erhalten. `retarget_allowed` und `base_target_id` werden ausschließlich aus dem Serverzustand gesetzt, nicht aus Clientdaten. Content-Zeilen sind keine Asset-Zeilen und verändern deren Identitäten nicht.

## Phase 2/3 content identity details

The additive migration is `Version008600Date20260918000000.php`; there is no
`Version008700` migration in this release. It creates `apc_content_identities`
and `apc_content_targets`. The content index is unique by
`user_id + sha256 + byte_size` and remains separate from `new`/`known` asset
matching. The server app version is 0.9.1.

`uploads/prepare` may return `contentAlreadyPresent` for a confirmed target.
The client then performs no PUT and no Complete, but can still run album sync.
This does not alter asset identities or merge equal-byte assets. Only confirmed
APC upload targets are backfilled; reserved, failed, incomplete, orphaned, and
deleted targets are excluded, and files are not re-hashed.

## Album semantics

`/albums/inventory` receives source-scoped album metadata and memberships,
including empty albums and assets belonging to several albums.
`/albums/sync` operates only on albums selected by the client. It restores every
membership whose asset is imported, skips non-imported members, performs no
transitive selection, and is idempotent. Known assets and
`contentAlreadyPresent` results can recover memberships without a new file
upload. The server never deletes an album membership merely because a source
omitted it.

## Packaging safety

`build-package.sh` sets `COPYFILE_DISABLE=1`, excludes AppleDouble metadata, and
fails validation if an archive contains `._*` or `.DS_Store`. This is required
because an earlier `._AlbumController.php` was interpreted as PHP source by
Nextcloud. The package contains runtime code only; tests and build artifacts are
excluded.
