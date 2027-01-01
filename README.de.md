<img src="docs/icon.png" width="96" alt="">

# Raidboard-Plugin für Unraid

[English](README.md) | Deutsch | [Español](README.es.md)

Freiwillige Ergänzung zur App Raidboard für [iPhone](https://github.com/phil1998n/Raidboard/tree/ios) und [Android](https://github.com/phil1998n/Raidboard). Die App läuft auch ohne das Plugin.

[![Ko-fi](https://img.shields.io/badge/Ko--fi-unterstützen-FF5E5B?logo=kofi&logoColor=white)](https://ko-fi.com/phil1998n)

<p>
<img src="docs/images/de/plans.webp" width="32%" alt="Geplante Aktionen">
<img src="docs/images/de/history.webp" width="32%" alt="Verlauf">
<img src="docs/images/de/hardware.webp" width="32%" alt="Lüfter, Grafikkarte und ZFS">
</p>
<img src="docs/images/de/unraid.webp" width="97%" alt="Einstellungsseite in Unraid">

<sub>Die Bilder zeigen erfundene Daten.</sub>

> Geprüft in einem Nachbau mit Unraids originaler Weboberfläche (7.2 bis 7.4) und auf einem echten Server mit 7.4.1 im Einsatz. **Unter Android braucht es die App ab Version 1.2: [herunterladen](https://github.com/phil1998n/Raidboard/releases/latest).** Ältere Fassungen der App beachten das Plugin nicht.

- **Sofortmeldungen (Android):** gibt Unraids Benachrichtigungen Ende-zu-Ende-verschlüsselt an das Handy weiter
- **SMART-Werte**, ohne schlafende Platten zu wecken
- **Verfügbare Plugin-Updates**, so wie Unraids eigene Prüfung sie findet
- **Verlauf** von Prozessor, Arbeitsspeicher, Temperaturen und Belegung über bis zu acht Wochen
- **Lüfter, Grafikkarten und ZFS**
- **Geplante Aktionen:** Container starten, stoppen oder neu starten, Server neu starten oder herunterfahren
- **Server im Heimnetz finden**, anfangs ausgeschaltet
- **Kachel** im Dashboard und eine Einstellungsseite auf Deutsch, Englisch und Spanisch

Das Plugin öffnet keinen Port, hat keinen Dauerdienst und verändert keine Datei von Unraid. Mehr dazu in [SECURITY.md](SECURITY.md) (Englisch).

## Installation

1. In Unraid unter *Apps* nach *Raidboard* suchen und installieren. Oder *Plugins → Plugin installieren* öffnen, diese Adresse einfügen und installieren:

   ```
   https://raw.githubusercontent.com/phil1998n/Raidboard_plugin/main/raidboard.plg
   ```
2. Für Sofortmeldungen unter *Einstellungen → Benachrichtigungseinstellungen* „Agenten“ ankreuzen.
   Warnungen dort eingeschaltet lassen, denn Neustart und Herunterfahren werden als Warnung angekündigt.
3. Die App [Raidboard](https://github.com/phil1998n/Raidboard) installieren, unter Android ab Version 1.2, und mit dem Server verbinden. Was das Plugin dazugibt, steht in der App unter *Einstellungen → Raidboard-Plugin*.

Benötigt Unraid 7.2 oder neuer. Updates findet Unraid von selbst. Drüberinstallieren behält die Einstellungen, Entfernen löscht sie.

## Unterstützen

Plugin und App sind kostenlos und werbefrei. Wenn sie dir gefallen, kannst du mir auf **[Ko-fi](https://ko-fi.com/phil1998n)** einen Kaffee spendieren.
Das ist freiwillig und schaltet nichts frei: Alle Funktionen sind kostenlos.

## Lizenz

[GPL-3.0-only](LICENSE), Copyright (C) 2026 Philipp Niebler. Unraid® ist eine eingetragene Marke von Lime Technology, Inc. Dieses Projekt steht in keiner Verbindung zu Lime Technology.
