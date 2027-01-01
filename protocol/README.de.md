# Connector API v1

[English](README.md) | Deutsch

Diese Beschreibung setzt eine frische Serverinstallation mit leerem Connector-Zustand voraus. Daten und Upgrade-Pfade früherer Entwicklungsstände werden nicht übernommen.

## Album-Inventar

`POST /index.php/apps/apple_photos_connector/api/v1/albums/inventory` überträgt ein versioniertes Album-Inventar als JSON über HTTPS und HTTP Basic/App-Passwort. Die Album-Identität kombiniert Benutzer, `sourceId` und PhotoKit-`localIdentifier`; Namen sind keine technischen Schlüssel. Fehlende Alben und Memberships werden nicht gelöscht; wiederholte Inventare sind idempotent und Sources bleiben getrennt.

`source.sourceId` muss eine UUID sein. Jede Collection benötigt `kind: "album"` oder `"folder"`. `assets` und `assetIdentities` müssen, wenn vorhanden, Listen nichtleerer Strings sein; wenn beide Felder gesendet werden, müssen sie übereinstimmen. Ungültige Formen ergeben HTTP 400. Asset-Identitäten, die nicht im Inventar derselben Source gefunden werden, werden ausgelassen und in `membershipsSkippedUnknown` gezählt. Unerwartete Serverfehler liefern HTTP 500 mit einer allgemeinen Fehlermeldung.

## Inventory und Identität

`POST /index.php/apps/apple_photos_connector/api/v2/inventory` erwartet `source` und `assets` gemäß `inventory-request.schema.json` sowie einen Header `Idempotency-Key` (UUID) pro Batch. Eine Wiederholung mit demselben Schlüssel liefert das erste Ergebnis erneut; derselbe Schlüssel mit anderem Inhalt ergibt HTTP 409. Mac- und iOS-Client verwenden nur noch v2. `…/api/v1/inventory` ist abgekündigt, antwortet mit `Deprecation`-Header und wird in einer späteren Serverversion entfernt. Der Server verwaltet die autoritative Import-Historie und antwortet mit `runId`, Zuständen und Upload-Tickets. `new` bedeutet, dass keine bestätigte Dateizuordnung existiert oder die zugeordnete Datei fehlt. Eine vorhandene zugeordnete Datei ergibt `known`, ebenso ein fehlendes Foto, das ein Administrator mit „Nicht wieder importieren“ markiert hat.

Stable Asset Identity bevorzugt den PhotoKit Cloud-Identifier. Fehlt er, wird die vorgesehene Source-/lokale Fallback-Identität verwendet. Unterschiedliche Sources werden niemals zusammengeführt. Datei- und Albumnamen sind keine Identitäten.

## Upload

Der Client sendet die Binärdaten über Nextclouds vorhandenes Files WebDAV. Prepare reserviert ein Upload Target unter dem konfigurierten Target Root und liefert den maßgeblichen Zielpfad zurück. Der Client validiert Root, Status, Identität, Größe, SHA-256 und deterministischen Dateinamen, führt den PUT aus und bestätigt anschließend mit Complete. Vorhandene Dateien werden nicht automatisch überschrieben.

Der vollständige Ablauf und Recovery-Fälle stehen in [uploads.md](uploads.md). Die JSON-Schemas in diesem Verzeichnis definieren Request- und Response-Strukturen; für die aktuelle Semantik sind zusätzlich die Implementierung und die Upload-Dokumentation maßgeblich.

## Albums

Album Membership ist von der Dateiübertragung getrennt. Nicht importierte Assets werden nicht als Membership aufgenommen. Fehlende Quelldaten führen nicht zu destruktiven Löschungen. Ordner werden nicht als Photos-Alben angelegt. Die `sourceId` beim Sync muss eine UUID sein; Auswahlfelder müssen Listen von Strings enthalten, sonst antwortet der Endpoint mit HTTP 400. Einzelne Sync-Fehler enthalten eine allgemeine Meldung statt interner Exception-Texte.

## Statuscodes und Sicherheit

Die API verwendet HTTPS, Nextcloud-Benutzer und App-Passwort sowie `Content-Type: application/json`. Anonyme und Cookie-only-Aufrufe werden abgewiesen. Requests sind benutzer- und source-isoliert; Validierungs- und Datenbankfehler dürfen keine Teiländerungen hinterlassen.

Für genaue Felder, Limits und Fehlerobjekte siehe die englische Referenz, die maschinenlesbaren Schemas und die Implementierung.

## Recovery fehlender Dateien

Beim normalen Inventar für ausgewählte Medien gilt eine vorhandene zugeordnete Nextcloud-Datei als `known`; eine fehlende Datei ergibt `new` mit Upload-Ticket. Die Wiederherstellung setzt ein weiterhin verfügbares Original in Apple Fotos voraus. Allein eine fehlende Datei startet keinen Import. Das frühere Feld `retransferMissing` wird nicht mehr gesendet; der Server ignoriert es weiterhin, falls ältere Clients es senden. Dies ist eine Existenzprüfung, keine allgemeine Inhalts-/Hash-Prüfung bekannter Dateien.
