<?php

declare(strict_types=1);

/**
 * Kälteanlage EnPI – Energieleistungskennzahl Kühlung (SEU)
 *
 * Stromverbrauch der Kälteerzeugung je Monat/Jahr und dessen Anteil am Gesamtstrom (Energiebericht, Tabelle 14),
 * im Design der Kachel „Kältezentrale“.
 *
 * Datenquellen:
 *  - Historie (Liste in der Instanz, vorbelegt mit 2020–2025 aus dem Energiebericht) – hat immer Vorrang
 *  - ab „Archiv ab Jahr“: Strom Kälte aus der Instanz „Kälteanlage Auswertung“ (Tageshistorie) oder aus einer Zählervariable,
 *    Gesamtstrom aus einer Zählervariable (Archiv, monatlich aggregiert)
 */
class KaelteanlageEnPI extends IPSModule
{
    private const ARCHIVE_GUID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';
    private const KAW_GUID = '{F47CC371-CE7C-4FEB-8110-B63A69CA6C3D}';
    private const MON = ['Jan', 'Feb', 'Mär', 'Apr', 'Mai', 'Jun', 'Jul', 'Aug', 'Sep', 'Okt', 'Nov', 'Dez'];
    private const MON_LONG = ['Januar', 'Februar', 'März', 'April', 'Mai', 'Juni', 'Juli', 'August', 'September', 'Oktober', 'November', 'Dezember'];
    private const DETAIL_ICON = "<span class='dbtn'><svg viewBox='0 0 16 16'><path d='M2 13 L6 8 L9 10.5 L14 4'/></svg></span>";

    private const SRC_KAW = 0;
    private const SRC_VAR = 1;

    /** Info-Button (Erklärung in einfachen Worten, Texte in tile.html) – nur im HTML-SDK sichtbar */
    private static function info(string $key): string
    {
        return "<span class='ibtn' data-i='$key'>i</span>";
    }

    public function Create()
    {
        parent::Create();

        // Datenquellen
        $this->RegisterPropertyInteger('SourceMode', self::SRC_KAW);
        $this->RegisterPropertyInteger('SourceID', 0);              // 0 = erste gefundene „Kälteanlage Auswertung“
        $this->RegisterPropertyInteger('ConsumptionVariableID', 0);
        $this->RegisterPropertyFloat('ConsumptionFactor', 1.0);
        $this->RegisterPropertyInteger('TotalVariableID', 0);
        $this->RegisterPropertyFloat('TotalFactor', 1.0);
        $this->RegisterPropertyInteger('StartYear', 2020);
        $this->RegisterPropertyInteger('EndYear', 0);               // 0 = aktuelles Jahr
        $this->RegisterPropertyInteger('ArchiveStartYear', 2026);
        $this->RegisterPropertyBoolean('AutoFreeze', true);
        $this->RegisterPropertyBoolean('EstimateAux', true);        // fehlende Pumpen + Steuerung ergänzen
        $this->RegisterPropertyFloat('AuxShareFixed', 0.0);         // % fest vorgeben, 0 = Mittelwert der vollständigen Monate
        $this->RegisterPropertyInteger('UpdateInterval', 60);       // Minuten

        // Historie (vorbelegt mit den Werten aus dem Energiebericht)
        $history = @file_get_contents(__DIR__ . '/history.json');
        $this->RegisterPropertyString('ManualValues', $history !== false ? $history : '[]');

        // Kachel
        $this->RegisterPropertyString('TileTitle', 'EnPI Kühlung (SEU)');
        $this->RegisterPropertyString('Assessment', 'Der Anteil von Strom für die Kälteerzeugung ist in den letzten Jahren durch die Optimierungen stetig runter gegangen. Durch die monatliche Erfassung erfolgt aktuell die Bewertung. Zudem wird der Stromanteil für die Kälteerzeugung ins Verhältnis zum Rohstoffeinsatz und zum Produktionsvolumen ins Verhältnis gesetzt. Auch hier sinkt der Stromanteil kontinuierlich.');
        $this->RegisterPropertyBoolean('ShowKPIs', true);
        $this->RegisterPropertyBoolean('ShowTrend', true);
        $this->RegisterPropertyBoolean('ShowAssessment', true);
        $this->RegisterPropertyInteger('ScaleMode', 0);             // 0 = Monate und Jahr getrennt, 1 = gemeinsam
        $this->RegisterPropertyBoolean('LowIsGood', true);
        $this->RegisterPropertyInteger('ColorLow', 0xC9ECD5);
        $this->RegisterPropertyInteger('ColorMid', 0xFDF0C2);
        $this->RegisterPropertyInteger('ColorHigh', 0xF9CFCF);
        $this->RegisterPropertyInteger('FontMode', 0);              // 0 = Google Fonts, 1 = lokal
        $this->RegisterPropertyString('FontPath', '/user/fonts/');
        $this->RegisterPropertyBoolean('CreateKPIVariables', true);

        $this->RegisterAttributeString('LastFreeze', '');
        $this->RegisterTimer('Update', 0, 'KEP_Update($_IPS[\'TARGET\']);');

        if (method_exists($this, 'SetVisualizationType')) {
            $this->SetVisualizationType(1);
        }
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();

        $this->RegisterMessage(0, IPS_KERNELSTARTED);

        foreach ($this->GetReferenceList() as $ref) {
            $this->UnregisterReference($ref);
        }
        foreach ([$this->kawID(), $this->ReadPropertyInteger('ConsumptionVariableID'), $this->ReadPropertyInteger('TotalVariableID')] as $id) {
            if ($id > 0 && IPS_ObjectExists($id)) {
                $this->RegisterReference($id);
            }
        }

        $this->profile('KEP.kWh', 2, ' kWh', 0);
        $this->profile('KEP.Percent', 2, ' %', 1);
        $kpi = $this->ReadPropertyBoolean('CreateKPIVariables');
        $this->MaintainVariable('Overview', 'EnPI Kühlung Übersicht', VARIABLETYPE_STRING, '~HTMLBox', 1, true);
        $this->MaintainVariable('ConsumptionYear', 'Strom Kälte laufendes Jahr', VARIABLETYPE_FLOAT, 'KEP.kWh', 10, $kpi);
        $this->MaintainVariable('ShareYear', 'Anteil Kälte laufendes Jahr', VARIABLETYPE_FLOAT, 'KEP.Percent', 11, $kpi);
        $this->MaintainVariable('ShareLastMonth', 'Anteil Kälte Vormonat', VARIABLETYPE_FLOAT, 'KEP.Percent', 12, $kpi);

        $this->SetTimerInterval('Update', max(0, $this->ReadPropertyInteger('UpdateInterval')) * 60 * 1000);
        $this->SetStatus($this->checkConfiguration());

        if (IPS_GetKernelRunlevel() === KR_READY) {
            $this->Update();
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->Update();
        }
    }

    // =====================================================================
    // Öffentliche Funktionen
    // =====================================================================

    /** Neu berechnen: HTML-Box, Kachel und Kennzahl-Variablen. */
    public function Update(): void
    {
        $this->autoFreezeIfDue();
        $data = $this->collectData();
        $html = $this->buildTile($data);
        $this->setValueIfChanged('Overview', $html);
        if ($this->ReadPropertyBoolean('CreateKPIVariables')) {
            $sum = $this->summary($data);
            $yd = $data[(int) date('Y')] ?? null;
            $this->setValueIfChanged('ConsumptionYear', round((float) ($yd['cy'] ?? 0.0), 1));
            $this->setValueIfChanged('ShareYear', round((float) ($yd['sy'] ?? 0.0) * 100, 2));
            if ($sum['lmS'] !== null) {
                $this->setValueIfChanged('ShareLastMonth', round($sum['lmS'] * 100, 2));
            }
        }
        $this->pushVisu((string) json_encode(['t' => 'v', 'ov' => $html, 'data' => $this->clientData($data)], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    /** Alle Werte als JSON: je Jahr c = kWh je Monat, s = Anteil (0…1), cy/sy = Jahreswerte. */
    public function GetTableData(): string
    {
        return (string) json_encode($this->collectData());
    }

    /**
     * Übernimmt abgeschlossene Monate (ab „Archiv ab Jahr“) in die Historie, sofern dort noch kein Eintrag steht.
     * Unvollständige Monate (Tageshistorie der Auswertung lückenhaft) werden ausgelassen.
     */
    public function FreezeCompletedMonths(): string
    {
        $rows = json_decode($this->ReadPropertyString('ManualValues'), true) ?: [];
        $have = [];
        foreach ($rows as $r) {
            $have[(int) $r['Year'] . '-' . (int) $r['Month']] = true;
        }
        $curY = (int) date('Y');
        $curM = (int) date('n');
        $from = max($this->ReadPropertyInteger('ArchiveStartYear'), $this->ReadPropertyInteger('StartYear'));
        if ($from > $curY) {
            return 'Archiv-Startjahr liegt in der Zukunft – nichts zu übernehmen.';
        }
        [$cons, $cov] = $this->readConsumption($from, $curY);
        $total = $this->readMonthly($this->ReadPropertyInteger('TotalVariableID'), $this->ReadPropertyFloat('TotalFactor'), $from, $curY);

        $added = 0;
        $skipped = [];
        for ($y = $from; $y <= $curY; $y++) {
            for ($m = 1; $m <= 12; $m++) {
                if ($y === $curY && $m >= $curM) {
                    break;
                }
                if (isset($have["$y-$m"]) || !isset($cons[$y][$m])) {
                    continue;
                }
                $days = (int) date('t', mktime(0, 0, 0, $m, 1, $y));
                if (isset($cov[$y][$m]) && $cov[$y][$m] < $days) {
                    $skipped[] = self::MON[$m - 1] . " $y ({$cov[$y][$m]}/$days Tage)";
                    continue;
                }
                $c = $cons[$y][$m];
                $t = $total[$y][$m] ?? 0.0;
                $rows[] = ['Year' => $y, 'Month' => $m, 'Consumption' => round($c, 1), 'Share' => $t > 0 ? round($c / $t * 100, 3) : 0];
                $added++;
            }
        }
        if ($added > 0) {
            usort($rows, static function ($a, $b) {
                return [(int) $a['Year'], (int) $a['Month'] === 0 ? 13 : (int) $a['Month']] <=> [(int) $b['Year'], (int) $b['Month'] === 0 ? 13 : (int) $b['Month']];
            });
            IPS_SetProperty($this->InstanceID, 'ManualValues', (string) json_encode($rows));
            IPS_ApplyChanges($this->InstanceID);
        }
        $msg = $added . ' Monat(e) in die Historie übernommen.';
        if (count($skipped)) {
            $msg .= ' Unvollständig, nicht übernommen: ' . implode(', ', $skipped) . '.';
        }
        $this->SendDebug('Historie', $msg, 0);
        return $msg;
    }

    /**
     * Ein Jahr (ab „Fortführung ab Jahr“) neu aus der Quelle übernehmen: Monatszeilen dieses Jahres in der Historie
     * löschen und abgeschlossene Monate neu übernehmen – z. B. nachdem Pumpen + Steuerung ergänzt wurden.
     */
    public function RebuildYear(int $Year): string
    {
        if ($Year < $this->ReadPropertyInteger('ArchiveStartYear')) {
            return "$Year liegt vor „Fortführung ab Jahr“ – Berichtswerte werden nicht überschrieben.";
        }
        $rows = json_decode($this->ReadPropertyString('ManualValues'), true) ?: [];
        $keep = array_values(array_filter($rows, static fn ($r) => (int) $r['Year'] !== $Year || (int) $r['Month'] === 0));
        $removed = count($rows) - count($keep);
        IPS_SetProperty($this->InstanceID, 'ManualValues', (string) json_encode($keep));
        IPS_ApplyChanges($this->InstanceID);
        return "$Year: $removed Monat(e) aus der Historie entfernt. " . $this->FreezeCompletedMonths();
    }

    /** Zeigt den verwendeten Anteil Pumpen + Steuerung, die Referenzmonate und die ergänzten Monate. */
    public function GetAuxInfo(): string
    {
        if ($this->ReadPropertyInteger('SourceMode') !== self::SRC_KAW) {
            return 'Nur bei Quelle „Kälteanlage Auswertung“.';
        }
        $a = $this->auxShare($this->kawHistory());
        $t = 'Anteil Pumpen + Steuerung: ' . ($a['share'] === null ? 'nicht ermittelbar (keine vollständigen Monate)' : $this->fmt($a['share'] * 100, 1) . ' %' . ($a['fixed'] ? ' (fest vorgegeben)' : ' (Mittelwert)')) . "\n";
        $t .= 'Vollständige Monate: ';
        $parts = [];
        foreach ($a['ref'] as $k => $v) {
            $parts[] = $k . ' ' . $this->fmt($v * 100, 1) . ' %';
        }
        $t .= (count($parts) ? implode(', ', $parts) : '–') . "\n";
        $parts = [];
        foreach ($a['missing'] as $k => $n) {
            $parts[] = "$k ($n Tage)";
        }
        $t .= 'Ohne Pumpen + Steuerung (wird ergänzt): ' . (count($parts) ? implode(', ', $parts) : '–');
        if (!$this->ReadPropertyBoolean('EstimateAux')) {
            $t .= "\nErgänzen ist ausgeschaltet.";
        }
        return $t;
    }

    public function GetVisualizationTile(): string
    {
        $data = $this->collectData();
        $init = json_encode([
            'ov'   => $this->buildTile($data),
            'data' => $this->clientData($data),
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $tpl = (string) @file_get_contents(__DIR__ . '/tile.html');
        return str_replace(['/*FONT*/', '"__INIT__"'], [$this->fontCSS(), $init], $tpl);
    }

    // =====================================================================
    // Daten
    // =====================================================================

    private function collectData(): array
    {
        $startY = $this->ReadPropertyInteger('StartYear');
        $endY = $this->ReadPropertyInteger('EndYear') > 0 ? $this->ReadPropertyInteger('EndYear') : (int) date('Y');
        $archY = max($startY, $this->ReadPropertyInteger('ArchiveStartYear'));
        $curY = (int) date('Y');
        $curM = (int) date('n');

        $years = [];
        for ($y = $startY; $y <= $endY; $y++) {
            $years[$y] = [
                'c'    => array_fill(1, 12, null),   // Strom Kälte kWh
                't'    => array_fill(1, 12, null),   // Gesamtstrom kWh
                's'    => array_fill(1, 12, null),   // Anteil 0…1
                'run'  => array_fill(1, 12, false),  // laufender Monat
                'part' => array_fill(1, 12, 0),      // > 0: Tage mit Daten (unvollständiger Monat)
                'est'  => array_fill(1, 12, 0),      // > 0: Tage mit ergänztem Pumpenstrom
                'cy'   => null,
                'sy'   => null,
            ];
        }

        // 1) Archiv / Auswertung
        if ($archY <= $endY) {
            [$cons, $cov, $est] = $this->readConsumption($archY, $endY);
            $total = $this->readMonthly($this->ReadPropertyInteger('TotalVariableID'), $this->ReadPropertyFloat('TotalFactor'), $archY, $endY);
            foreach ($cons as $y => $months) {
                foreach ($months as $m => $v) {
                    if (!isset($years[$y]) || ($y === $curY && $m > $curM) || $y > $curY) {
                        continue;
                    }
                    $years[$y]['c'][$m] = $v;
                    $years[$y]['run'][$m] = ($y === $curY && $m === $curM);
                    $years[$y]['est'][$m] = $est[$y][$m] ?? 0;
                    $days = (int) date('t', mktime(0, 0, 0, $m, 1, $y));
                    if (!$years[$y]['run'][$m] && isset($cov[$y][$m]) && $cov[$y][$m] < $days) {
                        $years[$y]['part'][$m] = $cov[$y][$m];
                    }
                }
            }
            foreach ($total as $y => $months) {
                foreach ($months as $m => $v) {
                    if (isset($years[$y])) {
                        $years[$y]['t'][$m] = $v;
                    }
                }
            }
        }

        // 2) Historie (Vorrang)
        foreach (json_decode($this->ReadPropertyString('ManualValues'), true) ?: [] as $row) {
            $y = (int) ($row['Year'] ?? 0);
            $m = (int) ($row['Month'] ?? -1);
            if (!isset($years[$y]) || $m < 0 || $m > 12) {
                continue;
            }
            $c = (float) ($row['Consumption'] ?? 0);
            $s = (float) ($row['Share'] ?? 0);
            if ($m === 0) {
                if ($c > 0) {
                    $years[$y]['cy'] = $c;
                }
                if ($s > 0) {
                    $years[$y]['sy'] = $s / 100;
                }
                continue;
            }
            if ($c > 0) {
                $years[$y]['c'][$m] = $c;
                $years[$y]['run'][$m] = false;
                $years[$y]['part'][$m] = 0;
                $years[$y]['est'][$m] = 0;
            }
            if ($s > 0) {
                $years[$y]['s'][$m] = $s / 100;
            }
        }

        // 3) Anteile und Jahreswerte
        foreach ($years as $y => &$d) {
            $sumC = 0.0;
            $sumCs = 0.0;
            $sumT = 0.0;
            $any = false;
            for ($m = 1; $m <= 12; $m++) {
                $c = $d['c'][$m];
                if ($c === null) {
                    $d['s'][$m] = null;
                    continue;
                }
                $any = true;
                if ($d['part'][$m] > 0) {
                    $d['s'][$m] = null; // Lücke in der Tageshistorie: Anteil wäre zu niedrig
                }
                if ($d['s'][$m] === null && $d['part'][$m] === 0 && $d['t'][$m] !== null && $d['t'][$m] > 0) {
                    $d['s'][$m] = $c / $d['t'][$m];
                }
                $sumC += $c;
                if ($d['s'][$m] !== null && $d['s'][$m] > 0) {
                    $sumCs += $c;
                    $sumT += $c / $d['s'][$m];
                }
            }
            if ($d['cy'] === null && $any) {
                $d['cy'] = $sumC;
            }
            if ($d['sy'] === null && $sumT > 0) {
                $d['sy'] = $sumCs / $sumT;
            }
            if (!$any && $d['cy'] === null) {
                unset($years[$y]);
            }
        }
        unset($d);
        return $years;
    }

    /**
     * Strom Kälte je Monat: [ [Jahr][Monat] => kWh, [Jahr][Monat] => Tage mit Daten, [Jahr][Monat] => Tage mit ergänztem Pumpenstrom ].
     * Quelle Auswertung: Tageswert = Kältemaschinen (ela) + Pumpen/Steuerung (eln). Fehlt eln an einem Tag mit ela,
     * wird er über den mittleren Pumpen-Anteil ergänzt (siehe auxShare()).
     */
    private function readConsumption(int $from, int $to): array
    {
        if ($this->ReadPropertyInteger('SourceMode') === self::SRC_VAR) {
            return [$this->readMonthly($this->ReadPropertyInteger('ConsumptionVariableID'), $this->ReadPropertyFloat('ConsumptionFactor'), $from, $to), [], []];
        }
        $hist = $this->kawHistory();
        $aux = $this->ReadPropertyBoolean('EstimateAux') ? $this->auxShare($hist)['share'] : null;
        $sum = [];
        $cov = [];
        $est = [];
        foreach ($hist as $r) {
            $y = (int) substr((string) $r['d'], 0, 4);
            $m = (int) substr((string) $r['d'], 5, 2);
            if ($y < $from || $y > $to || $m < 1) {
                continue;
            }
            $ela = isset($r['ela']) ? (float) $r['ela'] : null;
            $eln = isset($r['eln']) ? (float) $r['eln'] : null;
            $el = ($r['el'] ?? null) !== null ? (float) $r['el'] : null;
            if ($aux !== null && $ela !== null && $ela > 0 && ($eln === null || $eln <= 0)) {
                $el = $ela / (1 - $aux);   // Kältemaschinen + geschätzter Anteil Pumpen + Steuerung
                $est[$y][$m] = ($est[$y][$m] ?? 0) + 1;
            }
            if ($el === null) {
                continue;
            }
            $sum[$y][$m] = ($sum[$y][$m] ?? 0.0) + $el;
            $cov[$y][$m] = ($cov[$y][$m] ?? 0) + 1;
        }
        return [$sum, $cov, $est];
    }

    /** Tageshistorie der Auswertung (nur Zeilen mit Datum) */
    private function kawHistory(): array
    {
        $kaw = $this->kawID();
        if ($kaw === 0 || !function_exists('KAW_GetHistory')) {
            return [];
        }
        $hist = json_decode((string) @KAW_GetHistory($kaw), true);
        return array_values(array_filter(is_array($hist) ? $hist : [], static fn ($r) => is_array($r) && isset($r['d'])));
    }

    /**
     * Anteil Pumpen + Steuerung am Strom der Kältezentrale: Mittelwert der Monatsanteile aller vollständigen Monate
     * (mind. 20 Tage, an jedem Tag Kältemaschinen und Pumpen/Steuerung vorhanden) oder fester Wert aus der Instanz.
     */
    private function auxShare(array $hist): array
    {
        $fixed = $this->ReadPropertyFloat('AuxShareFixed');
        $mon = [];
        foreach ($hist as $r) {
            $k = substr((string) $r['d'], 0, 7);
            $ela = isset($r['ela']) ? (float) $r['ela'] : 0.0;
            $eln = isset($r['eln']) ? (float) $r['eln'] : 0.0;
            $mon[$k] = $mon[$k] ?? ['ela' => 0.0, 'eln' => 0.0, 'ok' => 0, 'miss' => 0];
            if ($ela > 0 && $eln > 0) {
                $mon[$k]['ela'] += $ela;
                $mon[$k]['eln'] += $eln;
                $mon[$k]['ok']++;
            } elseif ($ela > 0) {
                $mon[$k]['miss']++;
            }
        }
        $ref = [];
        $missing = [];
        foreach ($mon as $k => $v) {
            if ($v['miss'] > 0) {
                $missing[$k] = $v['miss'];
            } elseif ($v['ok'] >= 20) {
                $ref[$k] = $v['eln'] / ($v['eln'] + $v['ela']);
            }
        }
        ksort($ref);
        ksort($missing);
        $share = $fixed > 0 ? min(0.9, $fixed / 100) : (count($ref) ? array_sum($ref) / count($ref) : null);
        return ['share' => $share, 'fixed' => $fixed > 0, 'ref' => $ref, 'missing' => $missing];
    }

    /** Monatswerte eines Zählers aus dem Archiv: [Jahr][Monat] => kWh */
    private function readMonthly(int $vid, float $factor, int $from, int $to): array
    {
        $aid = $this->archiveID();
        if ($vid <= 0 || $aid === 0 || !IPS_VariableExists($vid) || !AC_GetLoggingStatus($aid, $vid)) {
            return [];
        }
        $isCounter = AC_GetAggregationType($aid, $vid) === 1;
        $rows = @AC_GetAggregatedValues($aid, $vid, 3, mktime(0, 0, 0, 1, 1, $from), mktime(23, 59, 59, 12, 31, $to), 0);
        $out = [];
        foreach (is_array($rows) ? $rows : [] as $r) {
            $v = $isCounter ? (float) $r['Avg'] : (float) $r['Max'] - (float) $r['Min'];
            $out[(int) date('Y', (int) $r['TimeStamp'])][(int) date('n', (int) $r['TimeStamp'])] = max(0.0, $v * ($factor != 0.0 ? $factor : 1.0));
        }
        return $out;
    }

    /** Kennzahlen für Kopf und Kacheln (Vergleich immer mit dem gleichen Zeitraum des Vorjahres). */
    private function summary(array $data): array
    {
        $y = (int) date('Y');
        $cur = $data[$y] ?? null;
        $last = 0; // letzter abgeschlossener Monat mit Daten (laufender Monat zählt nicht)
        if ($cur !== null) {
            for ($m = 1; $m <= 12; $m++) {
                if ($cur['c'][$m] !== null && !$cur['run'][$m]) {
                    $last = $m;
                }
            }
        }
        $ytd = static function (?array $d, int $upTo): array {
            $c = 0.0;
            $cs = 0.0;
            $t = 0.0;
            $n = 0;
            if ($d === null) {
                return [null, null];
            }
            for ($m = 1; $m <= $upTo; $m++) {
                if ($d['c'][$m] === null) {
                    continue;
                }
                $n++;
                $c += $d['c'][$m];
                if ($d['s'][$m] !== null && $d['s'][$m] > 0) {
                    $cs += $d['c'][$m];
                    $t += $d['c'][$m] / $d['s'][$m];
                }
            }
            return [$n > 0 ? $c : null, $t > 0 ? $cs / $t : null];
        };
        [$curC, $curS] = $last === 12 ? [$cur['cy'], $cur['sy']] : ($last > 0 ? $ytd($cur, $last) : [null, null]);
        [$prevC, $prevS] = $last === 12 && isset($data[$y - 1]) ? [$data[$y - 1]['cy'], $data[$y - 1]['sy']] : ($last > 0 ? $ytd($data[$y - 1] ?? null, $last) : [null, null]);

        // Vormonat
        $lm = (int) date('n') - 1;
        $ly = $y;
        if ($lm === 0) {
            $lm = 12;
            $ly--;
        }
        $lmS = $data[$ly]['s'][$lm] ?? null;
        $lmPrev = $data[$ly - 1]['s'][$lm] ?? null;

        // Entwicklung: erstes Jahr gegen letztes abgeschlossenes Jahr
        $full = array_filter($data, static fn ($d, $yy) => $yy < $y && $d['sy'] !== null, ARRAY_FILTER_USE_BOTH);
        $firstY = count($full) ? min(array_keys($full)) : null;
        $lastY = count($full) ? max(array_keys($full)) : null;

        return [
            'y' => $y, 'last' => $last,
            'curC' => $curC, 'curS' => $curS, 'prevC' => $prevC, 'prevS' => $prevS,
            'lm' => $lm, 'ly' => $ly, 'lmS' => $lmS, 'lmPrev' => $lmPrev,
            'firstY' => $firstY, 'lastY' => $lastY,
            'firstS' => $firstY !== null ? $data[$firstY]['sy'] : null,
            'lastS' => $lastY !== null ? $data[$lastY]['sy'] : null,
        ];
    }

    /** Kompakte Daten für das Detailfenster der Kachel (Werte werden im Browser gezeichnet). */
    private function clientData(array $data): array
    {
        $out = ['cur' => (int) date('Y'), 'years' => []];
        foreach ($data as $y => $d) {
            $out['years'][(string) $y] = [
                'c'    => array_map(static fn ($v) => $v === null ? null : round($v, 1), array_values($d['c'])),
                's'    => array_map(static fn ($v) => $v === null ? null : round($v * 100, 3), array_values($d['s'])),
                'run'  => array_values($d['run']),
                'part' => array_values($d['part']),
                'est'  => array_values($d['est']),
                'cy'   => $d['cy'] === null ? null : round($d['cy'], 1),
                'sy'   => $d['sy'] === null ? null : round($d['sy'] * 100, 3),
            ];
        }
        return $out;
    }

    // =====================================================================
    // Kachel
    // =====================================================================

    private function buildTile(array $data): string
    {
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $ico = self::DETAIL_ICON;
        $sum = $this->summary($data);
        $auxShare = null;
        $auxNote = '';
        $anyEst = false;
        foreach ($data as $d) {
            $anyEst = $anyEst || array_sum($d['est']) > 0;
        }
        if ($anyEst) {
            $auxShare = $this->auxShare($this->kawHistory())['share'];
            $auxNote = ' (Ø-Anteil ' . $this->fmt(($auxShare ?? 0) * 100, 1) . ' %)';
        }
        $y = $sum['y'];

        // ---------- Farbskala ----------
        $mVals = [];
        $yVals = [];
        foreach ($data as $d) {
            foreach ($d['s'] as $s) {
                if ($s !== null) {
                    $mVals[] = $s;
                }
            }
            if ($d['sy'] !== null) {
                $yVals[] = $d['sy'];
            }
        }
        if ($this->ReadPropertyInteger('ScaleMode') === 1) {
            $mVals = $yVals = array_merge($mVals, $yVals);
        }
        $scM = $this->scale($mVals);
        $scY = $this->scale($yVals);

        // ---------- Kopf ----------
        $pills = '';
        if ($sum['curS'] !== null) {
            $better = $sum['prevS'] !== null && $sum['curS'] <= $sum['prevS'];
            $cls = $sum['prevS'] === null ? 'p-info' : ($better ? 'p-ok' : 'p-pruefen');
            $txt = $sum['prevS'] === null ? 'Anteil ' . $y . ' ' . $this->pct($sum['curS']) : ($better ? 'unter Vorjahr' : 'über Vorjahr');
            $pills .= "<span class='pill $cls'>$txt</span>";
        }
        $src = $this->ReadPropertyInteger('SourceMode') === self::SRC_KAW ? 'Auswertung Kälteanlage' : 'Zähler';
        $pills .= "<span class='pill p-off' title='Bis " . ($this->ReadPropertyInteger('ArchiveStartYear') - 1) . " Werte aus der Historie (Energiebericht)'>ab " . $this->ReadPropertyInteger('ArchiveStartYear') . ": $src</span>";
        $stand = date('d.m.Y H:i');

        // ---------- Kennzahlen ----------
        $kpis = '';
        if ($this->ReadPropertyBoolean('ShowKPIs')) {
            $range = $sum['last'] > 0 ? ($sum['last'] === 12 ? '' : ' (Jan–' . self::MON[$sum['last'] - 1] . ')') : '';
            $cmp = function (?float $cur, ?float $prev, bool $pp) {
                if ($cur === null || $prev === null || $prev == 0.0) {
                    return ['off', '–'];
                }
                $d = $pp ? ($cur - $prev) * 100 : ($cur / $prev - 1) * 100;
                $cls = $d <= 0 ? 'ok' : 'pruefen';
                return [$cls, ($d > 0 ? '+' : '−') . $this->fmt(abs($d), 1) . ($pp ? ' Pp.' : ' %')];
            };
            [$c1, $d1] = $cmp($sum['curS'], $sum['prevS'], true);
            [$c2, $d2] = $cmp($sum['curC'], $sum['prevC'], false);
            [$c3, $d3] = $cmp($sum['lmS'], $sum['lmPrev'], true);
            [$c4, $d4] = $cmp($sum['lastS'], $sum['firstS'], true);
            $tiles = [
                ["Anteil Kälte $y$range", $sum['curS'] !== null ? $this->pct($sum['curS']) : '–', $sum['curS'] !== null ? $c1 : 'off',
                    'Vorjahr ' . ($sum['prevS'] !== null ? '<b>' . $this->pct($sum['prevS']) . '</b>' : '–') . " · <b class='c-$c1'>$d1</b>", "year:$y"],
                ["Strom Kälte $y$range", $sum['curC'] !== null ? $this->fmt($sum['curC'] / 1000, 1) . "<span class='u'> MWh</span>" : '–', '',
                    'Vorjahr ' . ($sum['prevC'] !== null ? '<b>' . $this->fmt($sum['prevC'] / 1000, 1) . ' MWh</b>' : '–') . " · <b class='c-$c2'>$d2</b>", "year:$y"],
                ['Anteil ' . self::MON_LONG[$sum['lm'] - 1] . ' ' . $sum['ly'], $sum['lmS'] !== null ? $this->pct($sum['lmS']) : '–', $sum['lmS'] !== null ? $c3 : 'off',
                    'Vorjahresmonat ' . ($sum['lmPrev'] !== null ? '<b>' . $this->pct($sum['lmPrev']) . '</b>' : '–') . " · <b class='c-$c3'>$d3</b>", 'year:' . $sum['ly']],
                ['Entwicklung seit ' . ($sum['firstY'] ?? '–'), $d4, $c4,
                    ($sum['firstY'] !== null ? $sum['firstY'] . ' <b>' . $this->pct($sum['firstS']) . '</b> → ' . $sum['lastY'] . ' <b>' . $this->pct($sum['lastS']) . '</b>' : 'noch keine Jahreswerte'), ''],
            ];
            foreach ($tiles as $i => [$lbl, $val, $cls, $sub, $dd]) {
                $kpis .= '<div class="tile"' . ($dd !== '' ? " data-d='$dd'" : '') . "><div class='th'><span class='lbl'>" . $e($lbl) . ($i === 0 ? self::info('kep_kpi') : '') . ($dd !== '' ? $ico : '') . '</span></div>'
                    . "<div class='big" . ($cls !== '' ? " c-$cls" : '') . "'>$val</div><div class='sub'>$sub</div></div>";
            }
            $kpis = "<div class='kpis'>$kpis</div>";
        }

        // ---------- Tabellen ----------
        $head = '<tr><th>Jahr</th>';
        foreach (self::MON as $mn) {
            $head .= "<th>$mn</th>";
        }
        $head .= '<th>Gesamt</th></tr>';

        $rowsC = '';
        $rowsS = '';
        foreach ($data as $yy => $d) {
            $cur = $yy === $y ? " class='cur'" : '';
            $rowsC .= "<tr$cur data-d='year:$yy'><td>$yy</td>";
            $rowsS .= "<tr$cur data-d='year:$yy'><td>$yy</td>";
            for ($m = 1; $m <= 12; $m++) {
                $c = $d['c'][$m];
                $s = $d['s'][$m];
                $mark = '';
                $tit = '';
                if ($d['run'][$m]) {
                    $mark = ' run';
                    $tit = " title='laufender Monat'";
                } elseif ($d['part'][$m] > 0) {
                    $mark = ' part';
                    $tit = " title='unvollständig: " . $d['part'][$m] . ' von ' . date('t', mktime(0, 0, 0, $m, 1, $yy)) . " Tagen'";
                } elseif ($d['est'][$m] > 0) {
                    $mark = ' est';
                    $tit = " title='Pumpen + Steuerung an " . $d['est'][$m] . " Tagen ergänzt (Ø-Anteil " . $this->fmt(($auxShare ?? 0) * 100, 1) . " %)'";
                }
                $rowsC .= "<td class='n$mark'$tit>" . ($c === null ? '' : $this->fmt($c, 0)) . '</td>';
                $rowsS .= "<td class='n$mark'$tit>" . ($s === null ? ($c !== null && $d['part'][$m] > 0 ? '–' : '') : $this->heatChip($s, $scM)) . '</td>';
            }
            $rowsC .= "<td class='n b'>" . ($d['cy'] === null ? '' : $this->fmt($d['cy'], 0)) . '</td></tr>';
            $rowsS .= "<td class='n b'>" . ($d['sy'] === null ? '' : $this->heatChip($d['sy'], $scY)) . '</td></tr>';
        }
        if ($rowsC === '') {
            $rowsC = $rowsS = "<tr><td colspan='14' class='empty'>Keine Daten vorhanden</td></tr>";
        }

        // Legende Farbskala
        [$lo, $mi, $hi] = $this->ReadPropertyBoolean('LowIsGood') ? ['niedrig', 'Median', 'hoch'] : ['hoch', 'Median', 'niedrig'];
        $legend = "<span class='lgd'><i style='background:" . $this->hex($this->ReadPropertyInteger('ColorLow')) . "'></i>$lo"
            . "<i style='background:" . $this->hex($this->ReadPropertyInteger('ColorMid')) . "'></i>$mi"
            . "<i style='background:" . $this->hex($this->ReadPropertyInteger('ColorHigh')) . "'></i>$hi</span>";

        // ---------- Jahresentwicklung ----------
        $trend = '';
        if ($this->ReadPropertyBoolean('ShowTrend')) {
            $max = count($yVals) ? max(array_merge($yVals, [0.0])) : 0.0;
            $bars = '';
            foreach ($data as $yy => $d) {
                if ($d['sy'] === null) {
                    continue;
                }
                $w = $max > 0 ? max(2, (int) round($d['sy'] / $max * 100)) : 0;
                $bars .= "<div class='ac' data-d='year:$yy'><span class='nm'>$yy" . ($yy === $y && $sum['last'] < 12 ? " <span class='spv'>bis " . self::MON[max(0, $sum['last'] - 1)] . '</span>' : '') . '</span>'
                    . "<span class='abar'><span class='af' style='width:$w%;background:" . $this->heatColor($d['sy'], $scY, true) . "'></span></span><span class='vl'>" . $this->pct($d['sy']) . '</span></div>';
            }
            $trend = "<div class='card'><h2>Jahresentwicklung Anteil" . self::info('kep_trend') . "</h2><div class='acs'>$bars</div></div>";
        }
        $assess = '';
        if ($this->ReadPropertyBoolean('ShowAssessment') && trim($this->ReadPropertyString('Assessment')) !== '') {
            $assess = "<div class='card'><h2>Bewertung</h2><p class='txt'>" . nl2br($e($this->ReadPropertyString('Assessment'))) . '</p></div>';
        }
        $bottom = ($trend !== '' || $assess !== '') ? "<div class='grid'>$trend$assess</div>" : '';

        $title = $e($this->ReadPropertyString('TileTitle'));
        $iOv = self::info('kep_overview');
        $iC = self::info('kep_cons');
        $iS = self::info('kep_share');
        $fontCSS = $this->fontCSS();

        return <<<HTML
<style>
  $fontCSS
  :root{
    --bg:#ffffff; --tile:#eef3fa; --head:#eef1f6; --line:#e4e8ef;
    --txt:#1e2a3b; --mut:#5d6778;
    --ok:#16a34a; --pruefen:#e8790c; --krit:#e5484d; --info:#2f6fe4; --off:#9aa3b2;
  }
  *{box-sizing:border-box;margin:0;padding:0}
  html,body{height:100%;background:transparent}
  .w{container-type:inline-size;min-height:100%;background:var(--bg);color:var(--txt);border-radius:16px;
     padding:clamp(10px,3cqi,20px);font-family:'Poppins',"Segoe UI",Roboto,-apple-system,sans-serif;font-size:13px;overflow:auto;
     display:flex;flex-direction:column;gap:12px}
  .hd{display:flex;flex-wrap:wrap;align-items:center;gap:6px 12px;margin-bottom:2px}
  .hd h1{font-size:clamp(16px,4cqi,22px);font-weight:700;letter-spacing:-.2px;flex:1 1 auto}
  .hd .stand{color:var(--mut);font-size:12px}
  .pill{display:inline-block;border-radius:999px;padding:3px 10px;font-size:11.5px;font-weight:600;white-space:nowrap}
  .pill::before{content:"● ";font-size:9px;vertical-align:1px}
  .p-ok{background:#e3f5e8;color:#15803d}
  .p-pruefen{background:#fdf1c7;color:#9a5b00}
  .p-krit{background:#fde4e4;color:#c0262c}
  .p-off{background:#eceff3;color:#6b7385}
  .p-info{background:#e3ecfd;color:#2456b8}

  .kpis{display:grid;gap:12px;grid-template-columns:repeat(2,minmax(0,1fr))}
  .grid{display:grid;gap:12px;grid-template-columns:1fr}
  .tile{background:var(--tile);border-radius:12px;padding:14px 16px;min-width:0}
  .th{display:flex;justify-content:space-between;align-items:center;gap:8px}
  .lbl{color:var(--mut);font-size:12.5px}
  .big{font-size:clamp(24px,5.2cqi,34px);font-weight:700;line-height:1.15;margin:4px 0 2px;letter-spacing:-.5px;white-space:nowrap}
  .big .u{font-size:.5em;font-weight:600;color:var(--mut);letter-spacing:0}
  .sub{color:var(--mut);font-size:11.5px;margin-top:4px}
  .sub b{color:var(--txt)}
  .c-ok,.sub b.c-ok{color:var(--ok)} .c-pruefen,.sub b.c-pruefen{color:var(--pruefen)} .c-krit{color:var(--krit)} .c-off,.sub b.c-off{color:var(--off)}

  .dbtn,.ibtn{display:none}
  .ibtn{width:17px;height:17px;border-radius:50%;background:#eef1f6;color:var(--mut);font:italic 700 11px/17px Georgia,serif;text-align:center;margin-left:6px;vertical-align:1px;flex:none;align-items:center;justify-content:center}
  .dbtn{width:17px;height:17px;border-radius:5px;background:#e3ecfd;align-items:center;justify-content:center;margin-left:6px;vertical-align:-3px;flex:none}
  .dbtn svg{width:11px;height:11px;fill:none;stroke:var(--info);stroke-width:2;stroke-linecap:round;stroke-linejoin:round}

  .card{border:1px solid var(--line);border-radius:12px;overflow:hidden;min-width:0}
  .card h2{font-size:14px;font-weight:700;padding:12px 14px;display:flex;align-items:center;flex-wrap:wrap;gap:4px 0}
  .card h2 .lgd{margin-left:auto}
  .tw{overflow-x:auto}
  table{width:100%;border-collapse:collapse;font:inherit;color:inherit}
  th{background:var(--head);color:var(--txt);font-weight:600;font-size:12px;text-align:right;padding:8px 10px;white-space:nowrap}
  td{text-align:right;padding:8px 10px;border-bottom:1px solid var(--line);font-variant-numeric:tabular-nums;white-space:nowrap}
  th:first-child,td:first-child{text-align:left;position:sticky;left:0;z-index:1}
  th:first-child{background:var(--head)} td:first-child{background:var(--bg);font-weight:600}
  th:last-child,td:last-child{border-left:1px solid var(--line)}
  tr:last-child td{border-bottom:none}
  tr.cur td{background:#f5f8fc}
  td.b{font-weight:700}
  td.run{font-style:italic;color:var(--info)}
  td.part{color:var(--mut)}
  td.part::after{content:"*"}
  td.est::before{content:"≈ ";color:var(--mut);font-weight:400}
  td.empty{text-align:left;color:var(--mut)}
  .hm{display:inline-block;min-width:52px;text-align:right;border-radius:6px;padding:2px 7px;font-weight:600}
  td.b .hm{font-weight:700}
  td.run .hm{font-style:italic}
  .lgd{display:inline-flex;align-items:center;gap:4px 6px;font-size:11px;font-weight:500;color:var(--mut)}
  .lgd i{display:inline-block;width:14px;height:10px;border-radius:3px;margin-left:6px}
  .note{color:var(--mut);font-size:11px;padding:8px 14px 10px;border-top:1px solid var(--line)}
  .note b{color:var(--info);font-style:italic}

  .acs{padding:2px 14px 12px;display:flex;flex-direction:column;gap:7px}
  .ac{display:grid;grid-template-columns:110px minmax(0,1fr) 52px;align-items:center;gap:10px;font-size:12.5px}
  .ac .nm{white-space:nowrap;overflow:hidden;text-overflow:ellipsis;font-weight:600}
  .ac .vl{text-align:right;font-weight:700;font-variant-numeric:tabular-nums}
  .spv{color:var(--mut);font-size:11px;font-weight:500;margin-left:4px}
  .abar{height:8px;border-radius:4px;background:var(--head);overflow:hidden}
  .af{display:block;height:100%;border-radius:4px}
  .txt{padding:0 14px 14px;color:#2b3a52;font-size:12.5px;line-height:1.6}

  @container (min-width:900px){
    .kpis{grid-template-columns:repeat(4,minmax(0,1fr))}
    .grid{grid-template-columns:minmax(0,1fr) minmax(0,1.2fr)}
  }
  @container (max-width:1100px){
    th{font-size:11px;padding:6px 6px}
    td{font-size:11.5px;padding:7px 6px}
    .hm{min-width:46px;padding:2px 5px}
  }
  /* Smartphone: alles kleiner, Tabellen horizontal scrollbar mit fester Jahresspalte */
  @container (max-width:520px){
    .w{font-size:11.5px;padding:10px;border-radius:12px;gap:8px}
    .hd{gap:4px 8px}
    .hd h1{font-size:15px}
    .hd .stand{width:100%;order:3;font-size:10.5px}
    .pill{font-size:10px;padding:2px 7px}
    .kpis,.grid{gap:8px}
    .tile{padding:9px 10px;border-radius:10px}
    .lbl{font-size:10.5px}
    .big{font-size:22px;margin:2px 0 0}
    .sub{font-size:10px;margin-top:2px}
    .card{border-radius:10px}
    .card h2{font-size:12px;padding:8px 10px}
    th{font-size:10px;padding:5px 5px}
    td{font-size:10.5px;padding:5px 5px}
    .hm{min-width:40px;padding:1px 4px}
    .lgd{font-size:9.5px}
    .acs{padding:2px 10px 8px;gap:5px}
    .ac{grid-template-columns:70px minmax(0,1fr) 44px;font-size:10.5px;gap:6px}
    .txt{padding:0 10px 10px;font-size:11px}
    .note{padding:6px 10px 8px;font-size:10px}
  }
  @container (max-width:330px){
    .kpis{grid-template-columns:minmax(0,1fr)}
  }
</style>
<div class="w">
  <div class="hd">
    <h1>$title$iOv</h1>
    $pills
    <span class="stand">Stand $stand</span>
  </div>
  $kpis
  <div class="card">
    <h2>Stromverbrauch Kälte (kWh)$iC</h2>
    <div class="tw"><table>$head$rowsC</table></div>
  </div>
  <div class="card">
    <h2>Anteil Kälte am Gesamtstrom$iS$legend</h2>
    <div class="tw"><table>$head$rowsS</table></div>
    <div class="note"><b>kursiv</b> = laufender Monat · * = unvollständiger Monat (Tageswerte fehlen, kein Anteil) · ≈ = Pumpen + Steuerung ergänzt$auxNote · Vergleiche mit dem Vorjahr nur über abgeschlossene Monate · Zeile antippen für Monatsverlauf</div>
  </div>
  $bottom
</div>
HTML;
    }

    private function heatChip(float $v, array $sc): string
    {
        return "<span class='hm' style='background:" . $this->heatColor($v, $sc, false) . ';color:' . $this->heatText($v, $sc) . "'>" . $this->pct($v) . '</span>';
    }

    /** Skala wie bedingte Formatierung in Excel: Minimum, 50. Perzentil, Maximum */
    private function scale(array $v): array
    {
        if (!count($v)) {
            return [0.0, 0.0, 0.0];
        }
        sort($v);
        $n = count($v);
        $p = ($n - 1) * 0.5;
        $lo = (int) floor($p);
        $hi = (int) ceil($p);
        return [$v[0], $v[$lo] + ($v[$hi] - $v[$lo]) * ($p - $lo), $v[$n - 1]];
    }

    /** Lage in der Skala 0 (bestes) … 1 (schlechtestes), Median = 0,5 */
    private function position(float $v, array $sc): float
    {
        [$min, $mid, $max] = $sc;
        if ($max - $min < 1e-12) {
            $p = 0.5;
        } elseif ($v <= $mid) {
            $p = $mid > $min ? 0.5 * ($v - $min) / ($mid - $min) : 0.5;
        } else {
            $p = $max > $mid ? 0.5 + 0.5 * ($v - $mid) / ($max - $mid) : 0.5;
        }
        $p = max(0.0, min(1.0, $p));
        return $this->ReadPropertyBoolean('LowIsGood') ? $p : 1.0 - $p;
    }

    /** $strong: kräftige Ampelfarbe (Balken), sonst helle Hintergrundfarbe aus der Instanz */
    private function heatColor(float $v, array $sc, bool $strong): string
    {
        $p = $this->position($v, $sc);
        [$a, $m, $b] = $strong ? [0x16A34A, 0xF5B82E, 0xE5484D]
            : [$this->ReadPropertyInteger('ColorLow'), $this->ReadPropertyInteger('ColorMid'), $this->ReadPropertyInteger('ColorHigh')];
        return $this->hex($p <= 0.5 ? $this->lerp($a, $m, $p * 2) : $this->lerp($m, $b, ($p - 0.5) * 2));
    }

    private function heatText(float $v, array $sc): string
    {
        $p = $this->position($v, $sc);
        return $p < 0.35 ? '#15803d' : ($p > 0.65 ? '#c0262c' : '#9a5b00');
    }

    private function lerp(int $a, int $b, float $t): int
    {
        $t = max(0.0, min(1.0, $t));
        $c = 0;
        foreach ([16, 8, 0] as $sh) {
            $x = ($a >> $sh) & 0xFF;
            $y = ($b >> $sh) & 0xFF;
            $c |= ((int) round($x + ($y - $x) * $t)) << $sh;
        }
        return $c;
    }

    private function hex(int $c): string
    {
        return sprintf('#%06X', $c & 0xFFFFFF);
    }

    private function fontCSS(): string
    {
        if ($this->ReadPropertyInteger('FontMode') === 1) {
            $path = htmlspecialchars($this->ReadPropertyString('FontPath'), ENT_QUOTES);
            $css = '';
            foreach ([400 => 'Regular', 500 => 'Medium', 600 => 'SemiBold', 700 => 'Bold'] as $w => $f) {
                $css .= "@font-face{font-family:'Poppins';font-style:normal;font-weight:$w;font-display:swap;"
                    . "src:local('Poppins $f'),local('Poppins-$f'),url('{$path}Poppins-$f.ttf') format('truetype')}\n";
            }
            return $css;
        }
        return "@import url('https://fonts.googleapis.com/css2?family=Poppins:wght@400;500;600;700&display=swap');\n";
    }

    // =====================================================================
    // Hilfsfunktionen
    // =====================================================================

    private function autoFreezeIfDue(): void
    {
        if (!$this->ReadPropertyBoolean('AutoFreeze')) {
            return;
        }
        // ab dem 2. des Monats, damit der Vormonat vollständig ist
        $key = date('Y-m');
        if ((int) date('j') < 2 || $this->ReadAttributeString('LastFreeze') === $key) {
            return;
        }
        $this->WriteAttributeString('LastFreeze', $key);
        $this->FreezeCompletedMonths();
    }

    private function checkConfiguration(): int
    {
        $endY = $this->ReadPropertyInteger('EndYear') > 0 ? $this->ReadPropertyInteger('EndYear') : (int) date('Y');
        if ($this->ReadPropertyInteger('ArchiveStartYear') > $endY) {
            return 102;
        }
        if ($this->ReadPropertyInteger('SourceMode') === self::SRC_KAW) {
            if ($this->kawID() === 0) {
                return 201;
            }
        } elseif (!$this->logged($this->ReadPropertyInteger('ConsumptionVariableID'))) {
            return 202;
        }
        if (!$this->logged($this->ReadPropertyInteger('TotalVariableID'))) {
            return 203;
        }
        return 102;
    }

    private function logged(int $vid): bool
    {
        $aid = $this->archiveID();
        return $vid > 0 && $aid > 0 && IPS_VariableExists($vid) && AC_GetLoggingStatus($aid, $vid);
    }

    private function kawID(): int
    {
        $id = $this->ReadPropertyInteger('SourceID');
        if ($id > 0) {
            return IPS_InstanceExists($id) ? $id : 0;
        }
        $list = IPS_GetInstanceListByModuleID(self::KAW_GUID);
        return count($list) ? (int) $list[0] : 0;
    }

    private function archiveID(): int
    {
        $list = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        return count($list) ? (int) $list[0] : 0;
    }

    private function profile(string $name, int $type, string $suffix, int $digits): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileText($name, '', $suffix);
        IPS_SetVariableProfileDigits($name, $digits);
    }

    private function setValueIfChanged(string $ident, $value): void
    {
        $id = @$this->GetIDForIdent($ident);
        if ($id && GetValue($id) !== $value) {
            $this->SetValue($ident, $value);
        }
    }

    private function pushVisu(string $json): void
    {
        if (method_exists($this, 'UpdateVisualizationValue')) {
            @$this->UpdateVisualizationValue($json);
        }
    }

    private function pct(?float $v): string
    {
        return $v === null ? '–' : $this->fmt($v * 100, 1) . ' %';
    }

    private function fmt($v, int $digits): string
    {
        return number_format((float) ($v ?? 0.0), $digits, ',', '.');
    }
}
