# Kälteanlage Auswertung (KAW)

Symcon-Modul zur Auswertung der Kälteanlage. Es liest die bereits vorhandenen Modbus-Variablen
(**EMU – Kälteanlage Pumpen Steuerung** und **ONI – Modbus Schnittstelle**) und erzeugt daraus
Betriebs-, Effizienz- und Energieleistungskennzahlen (EnPI) für das Energiemanagement nach **ISO 50001**.
Die Quellvariablen werden nur gelesen, nie verändert.

Das Modul ersetzt das bisherige **EER-Skript** („EER berechnen“) und das Skript **EER_Kachel_Visu**: Es rechnet
EER Erzeugung und System-EER selbst und erzeugt die Kachel „Kältezentrale“ im bisherigen Design.

## Umstieg vom EER-Skript

1. In der Aggregate-Liste je Kältemaschine die **Leistungsvariable (kW)** eintragen – die gleichen Variablen, die das EER-Skript für „Strom PCD54/56/57“ liest.
   Falls es kWh-Zähler je Maschine gibt, zusätzlich in der Spalte **Zähler kWh** (genauer für Tages-/Monatswerte).
2. Der EMU-Zähler steht für **Pumpen + Steuerung** (bisher `P_Neben`).
3. **Historie aus Archiv übernehmen** – damit sind Monat, Vormonat, Jahr und 12 Monate sofort gefüllt.
4. In der Kachel-Visualisierung die Variable **„Kältezentrale Übersicht“** als Kachel hinzufügen.
5. Wenn alles passt: EER-Skript und Visu-Skript samt Auslöser deaktivieren.

## Installation

1. Den Ordner `SymconKaelteanlage` in ein Git-Repository legen und in der **Modulverwaltung** (Kern-Instanzen → Modules) per URL hinzufügen,
   **oder** den Ordner direkt in das Modulverzeichnis kopieren (`/var/lib/symcon/modules/` bzw. `C:\ProgramData\Symcon\modules\`) und den Dienst neu starten.
2. Instanz hinzufügen → „Kälteanlage Auswertung“.
3. Die Objekt-IDs aus der bestehenden Installation sind bereits vorbelegt. Konfiguration prüfen, „Übernehmen“.
4. Optional: **Historie aus Archiv übernehmen** (Aktionsbereich), dann **Baseline berechnen**.

## Datenquellen (Vorbelegung)

| Bereich | Variablen |
|---|---|
| EMU (Pumpen + Steuerung) | Bezug Wh (46880, Faktor 0,001), Wirkleistung W (29940, Faktor 0,001), Scheinleistung (36866), U L1–L3, I L1–L3, cos φ L1–L3, Frequenz, Spannungsausfälle |
| ONI | Außentemperatur, Wärmemenge gesamt/links/rechts (kW), Durchfluss links/rechts (m³/h), ΔT VL-RL links/rechts, VL/RL-Temperatur und Druck Werkzeugkühlung, Sollwert Druck, Stellwert Druckregler, Tank WRG Pegel/Temperatur |
| Aggregate | Kältemaschinen PCD54/56/57_AH001 (Statuswort 0 = Aus, 1 = Ein, 2 = Störung, 4 = Sperre) |
| Janitza UMG 801 „Trafo 5 Ausgänge“ | Leistung und Wirkenergie je Kältemaschine (W / Wh, Faktor 0,001 → kW / kWh) |
| Störmeldungen | AlarmS1, AlarmS2 (1 = aktiv) |

### Alle Punkte der Modbus-Liste sind vorbelegt
Die Vorbelegung (`defaults.json`) ist aus der korrigierten Liste **ONI_Datenpunkte_Schnittstelle_GLT_korrigiert.xlsx** erzeugt.
Dort steht in Spalte M für jeden Datenpunkt, wo er im Modul verwendet wird, und in Spalte L, ob er in Symcon schon angelegt ist.

| Liste im Modul | Inhalt | Quelle |
|---|---|---|
| Aggregate | 54 Statuswörter: 3 Kältemaschinen, 14 Pumpen, 24 Freikühler-Lüfter, 3 Heizstufen, 4 Dachventilatoren, 6 Luftheizgeräte | Input 78–131 |
| Störmeldungen | 95 belegte Alarme S1–S130 | Discrete 0–129 |
| Grenzwertüberwachung | Tank Freikühler, Tanks PCD51/PCD31, Rücklauf Freikühler PCR21/PCR22 | Input 12, 20, 24, 26, 28 |
| Einzelfelder | Kreis 2 Werkzeugkühlung (Vorlauf PCB31-CT105, Rücklauf PCR31-CT102), Anzahl Lüfter Freikühler | Input 14, 18, 262, 264 |

Alle Listen sind mit den Objekt-IDs der Instanzen „ONI – Modbus Schnittstelle“ und „ONI Modbus Erweiterung“ vorbelegt
(Stand Screenshots 09.12.2026).

### Anzeigenamen und weitere Kältemaschinen
In der Aggregate-Liste gibt es neben der **Kennung** (z. B. PCD54) die Spalte **Name (Anzeige)** (vorbelegt: Trane, Trane, Lennox).
Der Name erscheint zusätzlich in beiden Kacheln, in Meldungen („Störung PCD54 (Trane 1)“) und in den Variablennamen.
Weitere Kältemaschinen: unten „Hinzufügen“, Typ „Kältemaschine“, Kennung, Name sowie Status-, Leistungs- und Zählervariable.
Das Schema passt die Karten automatisch an (bis 4 Maschinen große Karten, darüber kompakte Karten).
Die Kennung bleibt die Zuordnung der Pumpen (PCD58 → PCC58.x) – deshalb den Namen in der neuen Spalte pflegen, nicht in der Kennung.

### Strom der Kältemaschinen (Janitza UMG 801)

| Kältemaschine | Leistung | Zähler | Messpunkt |
|---|---|---|---|
| PCD54 (Trane) | 27023 | 52159 | Modul 7 |
| PCD56 (Trane) | 44225 | 17290 | Modul 8 |
| PCD57 (Lennox) | 55717 | 24870 | Master 1 |

Der Janitza liefert W bzw. Wh (die Anzeige skaliert automatisch auf kW/MWh/GWh). Deshalb sind
„Faktor Leistung Kältemaschinen“ und „Faktor Zähler Kältemaschinen“ mit **0,001** vorbelegt.
Falls die Rohwerte in Ihrer Instanz bereits kW/kWh sind: beide Faktoren auf 1 stellen.
Für die automatische Baseline müssen die Zähler 52159/17290/24870 archiviert sein (Aggregation „Zähler“).
Werden sie erst später archiviert, ergänzt „Historie aus Archiv übernehmen“ die bereits übernommenen Tage.

### Regelkreise und Stellglieder
| Regelkreis | Istwert | Sollwert (Faktor) | Toleranz / Verzögerung |
|---|---|---|---|
| Kondensationskühlung Tank PCD12 | Tank Freikühler PCD12-CT101 | Sollwert Tank Kondensationskühlung (0,1) | 2 K / 30 min, Hinweis |
| Freikühler PCD21 / PCD22 Rücklauf | PCR21-CT101 / PCR22-CT101 | Sollwert Regler Freikühler (0,1) | 2 K / 30 min, Hinweis |
| Werkzeugkühlung Vorlauf Kreis 1 / 2 | PCB31-CT102 / PCB31-CT105 | Sollwert Temperatur WK (0,1) | 1,5 K / 30 min, Warnung |

Stellglieder: Druckregler/FU Werkzeugkühlung (≥ 99,5 % für 30 min → Hinweis; Normalbetrieb ≈ 98 %), Mischer Kondensation PCR12/PCR13 (≥ 99 % für 60 min → Hinweis).
Je Regelkreis werden Sollwert und Abweichung, je Stellglied der Stellwert in % als Variable geführt und archiviert.

### Zweite Kachel „Kältezentrale Schema“
Vereinfachtes Anlagenschema im gleichen Design (Variable **„Kältezentrale Schema“** als Kachel hinzufügen):
Kältemaschinen mit Leistung/Sollwert/Pumpe, Freikühler PCD22/PCD21 mit allen Lüftern, Dachlüfter, Frostgrenze mit Außentemperatur,
Tank Kondensation mit Soll/Ist und Mischern, Defizitbeheizung, Tanks PCD31/PCD51 und WRG mit Füllstand und Grenzmarken,
Pumpen je Bereich, Luftheizgeräte und die beiden Werkzeugkühlkreise mit VL/RL/Spreizung/Durchfluss/Leistung.
Lüfter drehen und Leitungen fließen, wenn die Aggregate laufen. Zuordnung der Pumpen über das Kennzeichen:
PCC1x Kondensation, PCC2x Freikühler, PCC3x Werkzeugkühlung, PCC5x Kältemaschinen, PCC7x Wärmerückgewinnung.
Werkzeugkühlung als Pumpengruppe: Saugsammler → drei Pumpen mit FU-Box (Prozent = gemeinsamer Stellwert des Druckreglers, Einzeldrehzahlen sind in der ONI-Liste nicht enthalten) → Drucksammler mit Manometer → Kreis 1/2.
Die Rohrführung ist nach Funktion vereinfacht, nicht hydraulisch exakt.

### Tankniveaus (laut Bedienoberfläche)
| Tank | Trockenlauf | Oben | Überlauf | Frühwarnung im Modul |
|---|---|---|---|---|
| PCD21 (WRG) | 65 cm | 100 cm | 140 cm | < 75 / > 135 cm |
| PCD31 | 85 cm | 150 cm | 172 cm | < 95 / > 167 cm |
| PCD51 | 85 cm | 150 cm | 172 cm | < 95 / > 167 cm |

### Kachel-Erweiterungen
- Sollwert je Kältemaschine (Faktor 0,1: 80 = 8,0 °C)
- Karte „Pumpen & Freikühler“: Pumpen x von 14, Lüfter je Freikühler mit Rücklauf/Sollwert, weitere Aggregate, Lüfterlaufzeit
- Karte „Regelkreise“: Ist/Soll/Abweichung und Stellglieder als Balken
- ISO-Karte: Lüfterstunden je MWh Kälte

### Freikühl-Kennzahlen
Lüfterlaufzeit der Freikühler (heute, Monat, Jahr), Stunden Freikühl- und Mischbetrieb, Lüfterstunden je MWh Kälte.

## Interaktive Kachel: Diagramme, Details, Erklärungen (Symcon ≥ 7.1)

Die Instanz selbst ist eine Kachel (HTML-SDK): **Instanz „Kälteanlage Auswertung“ in die Kachel-Visualisierung ziehen.**
Oben rechts lässt sich zwischen **Übersicht** und **Schema** umschalten (Einstellung „Ansicht der Instanz-Kachel“).
Für zwei Kacheln nebeneinander zusätzlich eine Instanz **„Kälteanlage Ansicht“** anlegen (Modul in dieser Bibliothek).
Die bisherigen HTML-Box-Variablen bleiben als einfache Anzeige ohne Buttons erhalten.

- **Antippen** öffnet ein Detailfenster mit Verlauf (24 h, 7 Tage, 30 Tage, 12 Monate), Kennzahlen und Mouse-over-Werten:
  Kältemaschinen, Pumpen, Lüfter, Heizstufen · Kälteleistung · EER (auch Tabellenzeilen) · ISO 50001 (Monatsbalken, kWh/MWh gegen Baseline, CUSUM) ·
  Pumpen + Steuerung (EMU) · Freikühler · jeder Regelkreis und jedes Stellglied · Druck/FU · Kreis 1 und 2 · Tanks · Meldungsverlauf.
- **„i“** erklärt jeden Bereich in einfachen Worten; im Detailfenster erklärt „i“, wie das Diagramm zu lesen ist.
- Die Daten werden erst beim Antippen aus dem Archiv geladen – keine Dauerlast.
- „Quellwerte für Diagramme archivieren“ aktiviert die Archivierung der benötigten ONI-/Janitza-Werte (nur falls noch nicht archiviert). Verläufe füllen sich ab dann.
- **Meldungsverlauf:** Kommen/Gehen aller Meldungen mit Dauer (letzte 300).

## Ergebnisse

### Status
- **Gesamtstatus** (OK / Hinweis / Warnung / Störung), **Aktive Meldungen**, **Übersicht** (HTML-Kachel), **Sammelstörung**
- **Betriebsart:** Stillstand / Freikühlung / Mischbetrieb / Kältemaschinenbetrieb
- Kommunikationsüberwachung ONI und EMU über die Aktualisierung zyklisch gelesener Werte (ONI: Tank WRG Pegel). Die Variable „keep alive“ wird von Symcon an die SPS *geschrieben* und eignet sich dafür nicht.

Störungen werden sofort aktiv, Warnungen und Hinweise erst nach der eingestellten Verzögerung (Entprellung).
Neue Warnungen und Störungen werden ins Meldungsprotokoll geschrieben und optional per Push gemeldet (Kachel-Visualisierung oder WebFront).

### Kachel „Kältezentrale“
Design wie im bisherigen Visu-Skript (Poppins, Ampeln, Container-Queries: breit zweispaltig, mittel untereinander, schmal kompakt):
- **EER Erzeugung** (Kälte / Strom Kältemaschinen) und **System-EER** (inkl. Pumpen + Steuerung), live mit Ø 15 min und Ampel
- Status je Kältemaschine (Leistung, Aus, Störung, Sperre) und Pumpen + Steuerung
- Kälteleistung mit Lastverteilung Ring links/rechts
- Energiekennzahlen Heute, Gestern, Monat, Vormonat, Jahr, 12 Monate inkl. Anteil Pumpen
- zusätzlich: Gesamtstatus, aktive Meldungen und eine Karte „ISO 50001 – Energieleistung“

Ampel-Grenzen, Überschrift, Kreisnamen und Schrift (Google Fonts oder lokal) sind in der Instanz einstellbar.

### Live-Effizienz
- Kälteleistung, Kälteleistung berechnet aus Durchfluss × ΔT × 1,163 und deren Abweichung (Plausibilitätsprüfung der Fühler)
- **EER Erzeugung** = Kälteleistung / Leistung Kältemaschinen, **System-EER** = Kälteleistung / (Kältemaschinen + Pumpen + Steuerung), jeweils aktuell und Ø 15 min

### ISO 50001 – Energieleistungskennzahlen (EnPI)
| Kennzahl | Zeiträume |
|---|---|
| Stromverbrauch kWh (gesamt, Kältemaschinen, Pumpen + Steuerung) | heute, Vortag, Monat, Vormonat, Jahr, Vorjahr |
| Kälteenergie kWh | heute, Vortag, Monat, Vormonat, Jahr, Vorjahr |
| **EER Erzeugung** | heute, Vortag, Monat, Jahr, 12 Monate |
| **System-EER** bzw. System-JAZ | heute, Vortag, Monat, Vormonat, Jahr, Vorjahr, 12 Monate |
| Anteil Pumpen + Steuerung % | Monat, Jahr |
| **Spezifischer Stromverbrauch** kWh_el / MWh_Kälte | Monat, Jahr |
| **Freikühlanteil** (Kälteenergie im reinen Freikühlbetrieb) | Monat, Jahr |
| Kühlgradtage (relevante Variable) | Monat, Jahr |
| CO₂-Emissionen, Stromkosten | Monat, Jahr |
| 15-min-Leistungsspitze | heute, Monat, Jahr |
| **Baseline-Abweichung** % und **CUSUM** kWh | Monat bzw. seit Ende der Baseline |
| Datenabdeckung % | je Tag |

**Automatische Baseline:** Mit „Baseline automatisch berechnen“ (Standard: an) übernimmt das Modul nach Ende des
Zeitraums (Standard **01.06.–30.11.2026**) die Tageswerte aus dem Archiv und berechnet die Regression – einmalig je Zeitraum.
Es rechnet erst, wenn der Strom der Kältemaschinen in der Aggregate-Liste eingetragen ist, damit die Baseline den Gesamtstrom
enthält; bis dahin wird täglich erneut geprüft. Status per Schaltfläche „Baseline-Status“ bzw. `KAW_GetBaselineInfo()`.
Wird der Zeitraum geändert, rechnet das Modul neu. Hinweis: Juni–November deckt keine Wintermonate ab – Vergleiche im
Winter liegen außerhalb des Baseline-Bereichs der Kühlgradtage.

**Baseline (ISO 50006):** Tagesstrom = a + b · Kälteenergie/Tag + c · Kühlgradtage.
Zeitraum (z. B. ein repräsentatives Jahr) eintragen → **Baseline berechnen**. Das Modul ermittelt a, b, c per Regression,
speichert R² und die Anzahl der Tage und vergleicht ab dann jeden Tag den Ist-Verbrauch mit dem Erwartungswert.
Ein negativer CUSUM bedeutet Einsparung gegenüber der Baseline. Bei R² < 0,75 erscheint ein Hinweis.

**Nachweis/Audit:** **EnPI-Historie als CSV exportieren** legt ein Medienobjekt unterhalb der Instanz an
(Excel-kompatibel: Semikolon, Dezimalkomma) mit allen Tageswerten, Betriebsstunden je Betriebsart, Baseline und Abweichung.

### Aggregate
Je Eintrag: Status, Betriebsstunden (eigene Zählung oder SPS-Wert), Laufzeit heute, Starts heute/gesamt.
Meldungen: Störung, Sperre, **Takten** (mehr Starts pro Stunde als der Grenzwert).

### Netz & Hydraulik
- Spannungs- und Stromunsymmetrie, Spannungsabweichung, Phasenausfall, Frequenz, cos φ, Spannungsausfälle heute
- Spreizung Werkzeugkühlung (Low-ΔT), Vorlauftemperatur, Durchfluss, Druckabweichung, Druckregler am Anschlag, Tank WRG

## Öffentliche Funktionen

```php
KAW_Update(int $InstanzID);                                  // sofort auswerten
KAW_ImportHistory(int $InstanzID, int $Tage): string;        // Tageswerte aus dem Archiv übernehmen
KAW_CalculateBaseline(int $InstanzID): string;               // Regression über den Baseline-Zeitraum
KAW_AutoBaseline(int $InstanzID);                            // automatische Baseline (läuft per Timer)
KAW_GetBaselineInfo(int $InstanzID): string;                 // Status der Baseline
KAW_ExportCSV(int $InstanzID): string;                       // CSV-Export (auch als Medienobjekt)
KAW_GetHistory(int $InstanzID): string;                      // Tageshistorie als JSON
KAW_SetOperatingHours(int $InstanzID, int $Listenplatz, float $Stunden);
KAW_ResetTotals(int $InstanzID);
```

## Festlegungen und offene Punkte (Stand 09.12.2026)

| Punkt | Festlegung |
|---|---|
| EMU-Zähler | misst nur Pumpen + Steuerung |
| Strom Kältemaschinen | Janitza UMG 801 vorbelegt (W/Wh, Faktor 0,001); weitere Kältemaschinen in der Aggregate-Liste unten anhängen |
| Push-Meldungen | Kachel-Visualisierung – Instanz unter „Allgemein“ auswählen |
| Datenpunkte | alle Punkte der Modbus-Liste vorbelegt (siehe oben) |
| Baseline | 01.06.2026 – 30.11.2026, **automatisch** berechnet (siehe unten) |
| Kosten | keine Kostenberechnung (Spotmarkt) – Kostenvariablen werden nicht angelegt |
| Druckregler/FU | ID 44333 (Reg. 257), Faktor 0,1 in der Instanz – 98,6 % (vorher ID 50022) |
| Sollwert Temperatur WK | ID 26936 (Reg. 258), Faktor 0,1 – 10,0 °C (vorher ID 33535) |
| Sollwert Druck | ID 13657 (Reg. 259), Faktor 0,01 – 4,00 bar (vorher ID 33439); Drucküberwachung aktiv |
| Betriebsstunden | 45 Aggregate mit SPS-Betriebsstunden vorbelegt; SPS-Wert wird nur verwendet, wenn er ≥ 1 h ist, sonst zählt das Modul selbst |
| Sperre | wird bei allen Aggregaten als Hinweis gemeldet (aktuell: Heizstufen 1–3) |
| Mischer am Anschlag | nach 60 min als Hinweis |

## Modbus-Vorlage

`modbus_erweitert.json` ist die funktionierende Vorlage der ONI-Modbus-Instanz, erweitert um alle Punkte der Liste
(bestehende 22 Einträge unverändert, neue hinten angehängt). Adressregel der Vorlage: Discrete und 32-Bit-Werte (Real)
= Modbusadresse, 16-Bit-Werte = Modbusadresse + 1. Betriebsstunden und Einzel-E/A sind enthalten, aber inaktiv.

### modbus_nur_neue_Punkte.json (Stand 09.12.2026, 10:20)
- Profile: `ONI.Temperatur` (°C), `ONI.Niveau` (cm), `ONI.Prozent` (%), `ONI.Betriebsstunden` (h), `ONI.Luefter`.
- Faktor 0,1 auf die Sollwerte (Tank Kondensation, Freikühler PCD21/PCD22, Kältemaschinen) und die Mischer PCR12/PCR13 – die Variablen werden dadurch Float.
- 54 Betriebsstunden aktiv als UINT32 mit Faktor 1 (Float-Variable) und festem Ident `bh_<Kennzeichen>` – IDs bleiben beim Umstellen erhalten.
  Als FLOAT32 gelesen zeigten alle 0 h (09.12.2026).
- Datentyp, Funktionscode und Adresse der bisherigen Einträge sind unverändert, die automatisch erzeugten Idents bleiben gleich.
- Das Modul wendet seine Faktoren nur auf Integer-Rohwerte an und funktioniert daher vor und nach dem Neuimport.

## Systemlast

- Das Modul abonniert nur die Statusvariablen der Kältemaschinen (exakte Startzählung). Pumpen, Lüfter, Störmeldungen und
  alle Messwerte werden im Auswertetakt (Standard 60 s) gelesen – Push-Meldungen kommen daher spätestens nach einem Takt.
- Variablen und Attribute werden nur geschrieben, wenn sich der Wert ändert; Listen und Historie werden je Aufruf nur einmal gelesen.
- `modbus_nur_neue_Punkte.json` liest in 6 Datenblöcken statt 215 Einzeladressen (≈ 25 statt ≈ 1.290 Anfragen pro Minute):

| Block | Funktion | Adressen | Takt |
|---|---|---|---|
| Störmeldungen S5–S67 | 2 | 4–66 | 10 s |
| Störmeldungen S68–S130 | 2 | 67–129 | 10 s |
| Messwerte (Real) | 4 | 12–29 | 10 s |
| Statuswörter Aggregate | 4 | 79–132 | 10 s |
| Betriebsstunden | 4 | 139–246 | 5 min |
| Soll-/Stellwerte, Lüfteranzahl | 4 | 256–269 | 60 s |

  Meldet die Instanz danach Fehler (z. B. ILLEGAL DATA ADDRESS), lehnt die SPS einen Block ab – dann in der Instanz
  „Abfrage“ wieder auf „Einzelne Adressen“ stellen und das Intervall auf 30 s erhöhen.

## Smartphone

Beide Kacheln passen sich an: Unter ca. 520 px wird die Übersicht kompakt (kleinere Schrift und Abstände, zwei Spalten),
unter 640 px zeigt das Schema eine Hochkant-Ansicht mit den Bereichen untereinander. Animationen sind auf Smartphones aus
(Akku/CPU) und lassen sich auch für die Desktop-Ansicht abschalten („Schema animieren“).

## Hinweise

- Werden Umrechnungsfaktoren geändert, baut das Modul beim Übernehmen die Tageshistorie automatisch neu aus dem Archiv auf und berechnet die Baseline neu (manuell: „Historie neu aufbauen“ / `KAW_RebuildHistory($id)`).
- Bei Faktor 1 und Leistungen über 1.000 kW (EMU) bzw. 3.000 kW (Kältemaschine) erkennt das Modul W/Wh und stellt die Faktoren selbst auf 0,001 (einmalig, mit Neuaufbau der Historie). Ist keine System-EER möglich, nennt die Kachel den Grund.
- Leistungen über 1.000 kW (Pumpen + Steuerung) bzw. 3.000 kW (je Kältemaschine) werden als „unplausibel – Faktor prüfen“ gemeldet.

- Die Kacheln erzeugen Zahlen in SVG/CSS unabhängig von der Systemsprache (Dezimalpunkt). Vorher konnte eine deutsche Systemeinstellung das Schema zerstören (nur erste Buchstaben sichtbar, Symbole fehlten).

- **Baseline** bezieht sich auf den Gesamtstrom (Kältemaschinen + Pumpen + Steuerung).
- **Bezug (kWh):** Faktor 1, falls die Variable in kWh vorliegt (Anzeige „6,86 GWh“ kommt dann vom Profil).
- Die 15-min-Spitze ist eine Näherung aus der integrierten Gesamtleistung. Die Abrechnung erfolgt über den Netzbetreiber-Zähler.
- Der Freikühlanteil zählt nur reinen Freikühlbetrieb (keine Kältemaschine an). Ohne die Lüfterzahl-Variablen wird Mischbetrieb als Kältemaschinenbetrieb gezählt.
- CO₂-Faktor: Vorgabe 344 g/kWh (UBA, Strommix 2025). Bei Ökostrom-Vertrag den Faktor des Versorgers eintragen.
