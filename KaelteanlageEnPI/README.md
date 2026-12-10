# Kälteanlage EnPI (KEP)

Energieleistungskennzahl **Kühlung (SEU)** für das Energiemanagement nach ISO 50001:
Stromverbrauch der Kälteerzeugung je Monat und Jahr und dessen **Anteil am Gesamtstrom**
(Energiebericht Kap. 2.9, Tabelle 14). Design wie die Kachel „Kältezentrale“ (Poppins, Kacheln, Pills, i-Buttons, Detailfenster).

## Einrichten

1. Instanz hinzufügen → **„Kälteanlage EnPI Stromanteil“**.
2. **Quelle Strom Kälte**
   - *Kälteanlage Auswertung* (Standard): Monatssummen aus der Tageshistorie der Auswertung (Strom gesamt = Kältemaschinen + Pumpen/Steuerung).
     Leer gelassen wird die erste gefundene Instanz „Kälteanlage Auswertung“ verwendet.
   - *Zählervariable*: archivierter kWh-Zähler (Faktor 0,001 bei Wh, z. B. Janitza).
3. **Zähler Gesamtstrom** auswählen – Bezugsbasis für den Anteil: der **Zählerstand (Wirkarbeit, kWh/Wh)** des ganzen Werks,
   **keine Wirkleistung**. Er muss archiviert sein (Aggregation „Zähler“; Faktor wie oben).
   Schaltfläche **„Gesamtstrom prüfen“** zeigt Aggregation, ersten Archivtag und je Monat kWh und Tage mit Daten.
   Monate, für die der Gesamtstrom nicht vollständig archiviert ist (z. B. Archivierung erst seit Dezember), bekommen **keinen Anteil** („–“);
   ebenso Anteile ≥ 100 %. Fehlende Monate lassen sich unter **„Werte importieren“** nachtragen (Spalte Gesamtstrom, z. B. aus der Netzbetreiber-Abrechnung).
4. Instanz in die **Kachel-Visualisierung** ziehen (Symcon ≥ 7.1). Für WebFront/HTML-Box: Variable **„EnPI Kühlung Übersicht“**.

> Bitte prüfen, ob „Strom Kälte“ im Energiebericht dieselbe Abgrenzung hat wie die Auswertung (Kältemaschinen + Pumpen + Steuerung).
> Falls nicht, die Quelle auf den passenden Zähler umstellen.

## Datenlogik

| Zeitraum | Quelle |
|---|---|
| 2020–2025 | **Historie** in der Instanz, vorbelegt mit den Werten aus dem Energiebericht |
| ab *Fortführung ab Jahr* (2026) | Auswertung bzw. Zähler, Anteil = Strom Kälte / Gesamtstrom |

- Einträge in der Historie haben immer **Vorrang**, damit lassen sich Monate korrigieren.
- Monat **„Gesamt (Jahr)“** überschreibt die Jahresspalte. So bleiben die Jahressummen des Berichts exakt
  (der Bericht hat mit ungerundeten Monatswerten summiert, z. B. 2020: 1.911.374 statt 1.911.373 kWh).
- **Fortführung:** Am 2. jedes Monats werden alle abgeschlossenen Monate automatisch in die Historie geschrieben
  (abschaltbar, manuell per Schaltfläche). Damit bleiben die Werte erhalten, auch wenn Archiv oder Tageshistorie (800 Tage) später kürzer werden.
  Monate mit Lücken in der Tageshistorie werden **nicht** übernommen und in der Kachel mit * markiert, für sie wird kein Anteil berechnet.
- **Dauerbetrieb:** Das Modul läuft ohne Enddatum. „Letztes Jahr = 0“ heißt: jedes neue Jahr erscheint automatisch.
  Jeder abgeschlossene Monat wird dauerhaft in der Historie gespeichert (Strom Kälte und Gesamtstrom), damit er nicht von der
  Tageshistorie der Auswertung (rund 800 Tage) oder vom Archiv abhängt. Monate mit Datenlücke werden zunächst zurückgehalten
  (falls noch nachimportiert wird) und spätestens 4 Wochen nach Monatsende auf den ganzen Monat hochgerechnet (markiert mit ≈).
  Fehlt der Gesamtstrom beim Speichern noch, wird er nachgetragen, sobald er im Archiv vollständig ist.
- **Fehlende Pumpen + Steuerung ergänzen** (Standard: an): Hat die Auswertung an einem Tag Strom der Kältemaschinen, aber keinen EMU-Wert
  (z. B. 2026 Januar–April), wird der Tag hochgerechnet: Strom Kälte = Kältemaschinen / (1 − Anteil Pumpen + Steuerung).
  Der Anteil ist der **Mittelwert der Monatsanteile aller vollständigen Monate** (mind. 20 Tage mit beiden Messungen) oder ein fest
  eingetragener Wert. Ergänzte Monate sind in der Kachel mit **≈** markiert. Schaltfläche „Anteil Pumpen + Steuerung anzeigen“ zeigt
  den Mittelwert, die Referenzmonate und die ergänzten Monate (`KEP_GetAuxInfo($id)`).
- **Werte importieren:** Zeilen `Jahr;Monat;Strom Kälte kWh;Anteil %;Gesamtstrom kWh;Hinweis` (deutsche Zahlen erlaubt, leere Felder behalten
  den vorhandenen Wert). Beispiel nur Gesamtstrom: `2026;5;;;1.350.000`. Ein ausgefüllter **Hinweis** markiert den Monat als geschätzt (≈, Hinweis als Tooltip).
- **Geprüfte Werte 2026** (mitgeliefert, beim Update einmalig in die Historie übernommen):
  Mai–Nov wie gemessen; März/April gemessen ohne Pumpen + Steuerung und mit dem mittleren Anteil 48,1 % ergänzt
  (85.618 → 164.967 kWh, 69.154 → 133.245 kWh); Januar (keine Messung) und Februar (nur Teilmessung) aus dem Vorjahresmonat ×
  1,059 (Verhältnis Mai–Nov 2026/2025) geschätzt: 150.286 bzw. 146.821 kWh. Zur Plausibilität: März nach Vorjahresmethode 163.921 kWh.
- **Gesamtstrom 2026** (Jan–Nov) aus den Monatswerten des Netzbetreibers mitgeliefert (Summe 15.185.023 kWh).
  Mai 2026 korrigiert: Pumpen + Steuerung fehlten an 3 Tagen, mit dem Mai-Tagesmittel 2.368 kWh ergänzt → 161.157 kWh.
- **Vergleiche** mit dem Vorjahr laufen nur über Monate, die in beiden Jahren vollständig vorliegen (Beschriftung z. B. „Mai–Nov“).
- **Jahr neu übernehmen:** Wurden falsche Monate schon in die Historie übernommen, löscht `KEP_RebuildYear($id, 2026)` (Schaltfläche)
  die Monatszeilen dieses Jahres und übernimmt die abgeschlossenen Monate neu. Jahre vor „Fortführung ab Jahr“ (Berichtswerte) sind geschützt.
- Der **laufende Monat** ist kursiv/blau. Alle Vergleiche mit dem Vorjahr laufen nur über **abgeschlossene Monate** (z. B. Jan–Nov gegen Jan–Nov).

## Kachel

- Kopf: Überschrift, Pill „unter/über Vorjahr“, Datenquelle, Stand
- Kennzahlen: Anteil laufendes Jahr, Strom Kälte laufendes Jahr (MWh), Anteil Vormonat gegen Vorjahresmonat, Entwicklung seit dem ersten Jahr (Prozentpunkte)
- Tabelle **Stromverbrauch Kälte (kWh)** und Tabelle **Anteil Kälte am Gesamtstrom** mit Farbskala wie im Bericht
  (Minimum grün, Median gelb, Maximum rot; Monate und Gesamtspalte getrennt skaliert, umstellbar)
- Jahresentwicklung als Balken, Bewertungstext (frei änderbar)
- **Antippen** einer Jahreszeile oder Kennzahl öffnet den Monatsverlauf: Strom je Monat und Anteil im Vergleich zum Vorjahr, mit Mouse-over-Werten und Jahreswechsel
- **„i“** erklärt jeden Bereich in einfachen Worten
- Smartphone: kompakte Darstellung, Tabellen horizontal scrollbar mit fester Jahresspalte
- Tablet (z. B. iPad hochkant, Kachel ca. 520–960 px breit): kompakte Tabellen, alle 14 Spalten passen ab etwa 700 px;
  bei schmaleren Kacheln bleiben Jahr und Gesamt beim seitlichen Wischen stehen. Geschätzte Werte sind hier gepunktet unterstrichen
- Touch: keine „hängenbleibende“ Hover-Markierung nach dem Antippen, keine automatische Schriftvergrößerung durch iOS

## Variablen

| Variable | Inhalt |
|---|---|
| EnPI Kühlung Übersicht | HTML-Box (ohne Buttons) |
| Strom Kälte laufendes Jahr | kWh inkl. laufendem Monat |
| Anteil Kälte laufendes Jahr | % |
| Anteil Kälte Vormonat | % |

## Öffentliche Funktionen

```php
KEP_Update(int $InstanzID);                              // neu berechnen
KEP_FreezeCompletedMonths(int $InstanzID): string;       // abgeschlossene Monate in die Historie übernehmen
KEP_GetTableData(int $InstanzID): string;                // alle Werte als JSON
KEP_RebuildYear(int $InstanzID, int $Jahr): string;      // Jahr neu aus der Auswertung übernehmen
KEP_GetAuxInfo(int $InstanzID): string;                  // Anteil Pumpen + Steuerung und ergänzte Monate
KEP_CheckTotal(int $InstanzID): string;                  // Gesamtstromzähler prüfen
KEP_ImportValues(int $InstanzID, string $Text): string;  // Werte in die Historie übernehmen
```
