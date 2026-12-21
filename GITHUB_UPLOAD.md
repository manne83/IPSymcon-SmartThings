# Auf GitHub hochladen und in IP-Symcon installieren

## 1. Repository füllen

1. `https://github.com/manne83/IPSymcon-SmartThings` öffnen.
2. **Add file → Upload files** auswählen.
3. Den Inhalt des entpackten Pakets in das Upload-Feld ziehen. Die Ordner
   `SmartThings` und `libs` sowie `library.json` müssen direkt auf der obersten
   Ebene liegen.
4. Als Beschreibung `Add SmartThings module version 0.1` eintragen und
   **Commit changes** anklicken.

## 2. In IP-Symcon installieren

1. In der Verwaltungskonsole **Kerninstanzen → Modulverwaltung** öffnen.
2. **Modul hinzufügen** auswählen.
3. Die Repository-URL eintragen:
   `https://github.com/manne83/IPSymcon-SmartThings`
4. Eine Instanz vom Hersteller **Samsung** und Typ **SmartThings** erstellen.
5. **Redirect-URL anzeigen** anklicken und die Adresse in der SmartThings-App
   (OAuth-In) eintragen.
6. Client-ID und Client-Secret eintragen, übernehmen und **Samsung-Anmeldelink
   anzeigen** anklicken. Link öffnen und mit dem Samsung-Konto anmelden.
7. **Verbindung testen und Geräte suchen** anklicken.
8. Erst nach erfolgreichem Test **Aktiv** einschalten und übernehmen.

Zugangsdaten, Tokens oder vollständige Debug-Ausgaben niemals in GitHub
hochladen.
