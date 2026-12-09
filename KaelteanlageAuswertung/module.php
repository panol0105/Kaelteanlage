<?php

declare(strict_types=1);

/**
 * Kälteanlage Auswertung
 *
 * Wertet die vorhandenen Modbus-Variablen (EMU-Energiezähler + ONI-Schnittstelle)
 * einer Kälteanlage aus:
 *  - Live-Kennzahlen (Kälteleistung, EER, Plausibilität)
 *  - Energieleistungskennzahlen (EnPI) nach ISO 50001 / ISO 50006 mit Baseline, CUSUM,
 *    Freikühlanteil, Kühlgradtagen, CO2, Kosten und Datenabdeckung
 *  - Aggregate (Kältemaschinen, Pumpen, Lüfter): Laufzeiten, Starts, Takten, Störung, Sperre
 *  - Netzqualität, Hydraulik, Störmeldungen, Kommunikationsüberwachung
 *  - Gesamtstatus mit Entprellung und optionaler Push-Benachrichtigung
 */
class KaelteanlageAuswertung extends IPSModule
{
    /** kleines Diagramm-Symbol für Detail-Buttons (nur im HTML-SDK sichtbar) */
    private const DETAIL_ICON = "<span class='dbtn'><svg viewBox='0 0 16 16'><path d='M2 13 L6 8 L9 10.5 L14 4'/></svg></span>";

    private const L_OK = 0;

    /** Info-Button (Erklärung in einfachen Worten, Texte in tile.html) – nur im HTML-SDK sichtbar */
    private static function info(string $key): string
    {
        return "<span class='ibtn' data-i='$key'>i</span>";
    }
    private const L_INFO = 1;
    private const L_WARN = 2;
    private const L_FAULT = 3;
    private const LEVEL_TEXT = [0 => 'OK', 1 => 'Hinweis', 2 => 'Warnung', 3 => 'Störung'];

    private const TYPE_CHILLER = 0;
    private const TYPE_PUMP = 1;
    private const TYPE_FAN = 2;
    private const TYPE_OTHER = 3;

    private const MODE_IDLE = 0;
    private const MODE_FREE = 1;
    private const MODE_MIXED = 2;
    private const MODE_CHILLER = 3;
    private const MODE_TEXT = [0 => 'Stillstand', 1 => 'Freikühlung', 2 => 'Mischbetrieb', 3 => 'Kältemaschinenbetrieb'];

    private const MAX_AGGREGATES = 80;
    private const HISTORY_DAYS = 800;
    private const ARCHIVE_GUID = '{43192F0B-135B-4CE7-A0A7-1475603F3060}';

    /** Quellvariablen: Property => Vorgabe-ID aus der bestehenden Installation */
    private const SOURCES = [
        // EMU – Kälteanlage Pumpen Steuerung
        'EnergyCounterID'     => 46880,
        'ActivePowerID'       => 29940,
        'ApparentPowerID'     => 36866,
        'VoltageL1ID'         => 20940,
        'VoltageL2ID'         => 12148,
        'VoltageL3ID'         => 17890,
        'CurrentL1ID'         => 27488,
        'CurrentL2ID'         => 12127,
        'CurrentL3ID'         => 39886,
        'PowerFactorL1ID'     => 39730,
        'PowerFactorL2ID'     => 57418,
        'PowerFactorL3ID'     => 13458,
        'FrequencyID'         => 58629,
        'PowerFailuresID'     => 57022,
        // ONI – Modbus Schnittstelle
        'OutdoorTempID'       => 34111,
        'CoolingTotalID'      => 17990,
        'CoolingLeftID'       => 48432,
        'CoolingRightID'      => 14368,
        'FlowLeftID'          => 39864,
        'FlowRightID'         => 27445,
        'DeltaTLeftID'        => 31352,
        'DeltaTRightID'       => 28692,
        'SupplyTempID'        => 37202,
        'ReturnTempID'        => 27210,
        'SupplyTemp2ID'       => 10299,  // ONI Modbus Erweiterung: Vorlauf PCB31-CT105
        'ReturnTemp2ID'       => 42142,  // ONI Modbus Erweiterung: Rücklauf PCR31-CT102
        'SupplyPressureID'    => 12368,
        'PressureSetpointID'  => 13657,  // Sollwert Druck Werkzeugkühlung (Faktor in der Instanz, 4,00 bar)
        'TankLevelID'         => 39657,
        'TankTempID'          => 53465,
        'CommCheckID'         => 39657,  // zyklisch gelesener Wert (Tank WRG Pegel); „keep alive“ 55816 wird von Symcon geschrieben und taugt nicht
        'FreeCoolerFans1ID'   => 42976,  // Anzahl Lüfter Ein Freikühler PCD21
        'FreeCoolerFans2ID'   => 20090,  // Anzahl Lüfter Ein Freikühler PCD22
    ];

    // =====================================================================
    // Lebenszyklus
    // =====================================================================

    public function Create()
    {
        parent::Create();

        foreach (self::SOURCES as $property => $default) {
            $this->RegisterPropertyInteger($property, $default);
        }

        // Vorbelegung aus der korrigierten Modbus-Liste (defaults.json, erzeugt aus ONI_Datenpunkte_Schnittstelle_GLT_korrigiert.xlsx)
        $defaults = json_decode((string) @file_get_contents(__DIR__ . '/defaults.json'), true) ?: [];
        $this->RegisterPropertyString('Aggregates', json_encode($defaults['Aggregates'] ?? []));
        $this->RegisterPropertyString('Alarms', json_encode($defaults['Alarms'] ?? []));
        $this->RegisterPropertyString('Limits', json_encode($defaults['Limits'] ?? []));
        $this->RegisterPropertyString('Loops', json_encode($defaults['Loops'] ?? []));
        $this->RegisterPropertyString('Actuators', json_encode($defaults['Actuators'] ?? []));

        // Allgemein
        $this->RegisterPropertyInteger('UpdateInterval', 60);
        $this->RegisterPropertyInteger('WarningDelay', 120);
        $this->RegisterPropertyInteger('CommTimeout', 300);
        $this->RegisterPropertyBoolean('EnableArchive', true);
        $this->RegisterPropertyInteger('NotificationType', 1);
        $this->RegisterPropertyInteger('NotificationInstanceID', 0);

        // Skalierung
        $this->RegisterPropertyFloat('EnergyCounterFactor', 0.001);   // EMU: Wh -> kWh
        $this->RegisterPropertyFloat('ActivePowerFactor', 0.001);     // EMU: W -> kW
        $this->RegisterPropertyFloat('HeatCapacity', 1.163);
        $this->RegisterPropertyFloat('ChillerSetpointFactor', 0.1);
        $this->RegisterPropertyFloat('PressureSetpointFactor', 0.01);
        $this->RegisterPropertyFloat('HoursFactor', 1.0);
        $this->RegisterPropertyFloat('ChillerPowerFactor', 0.001);    // Janitza UMG 801: W -> kW
        $this->RegisterPropertyFloat('ChillerCounterFactor', 0.001);  // Janitza UMG 801: Wh -> kWh

        // Kachel-Visualisierung
        $this->RegisterPropertyString('TileTitle', 'Kältezentrale');
        $this->RegisterPropertyString('RingLeftName', 'Ring links');
        $this->RegisterPropertyString('RingRightName', 'Ring rechts');
        $this->RegisterPropertyFloat('MinChillerPower', 0.5);
        $this->RegisterPropertyFloat('GenThresholdOk', 3.0);
        $this->RegisterPropertyFloat('GenThresholdCheck', 2.3);
        $this->RegisterPropertyFloat('SysThresholdOk', 2.5);
        $this->RegisterPropertyFloat('SysThresholdCheck', 1.8);
        $this->RegisterPropertyInteger('FontMode', 0);
        $this->RegisterPropertyString('FontPath', '/user/fonts/');
        $this->RegisterPropertyBoolean('SchemaAnimation', true);

        // Grenzwerte
        $this->RegisterPropertyFloat('NominalVoltage', 230.0);
        $this->RegisterPropertyFloat('VoltageTolerance', 10.0);
        $this->RegisterPropertyFloat('VoltageImbalanceMax', 2.0);
        $this->RegisterPropertyFloat('CurrentImbalanceMax', 10.0);
        $this->RegisterPropertyFloat('CurrentImbalanceMinCurrent', 20.0);
        $this->RegisterPropertyFloat('FrequencyTolerance', 0.5);
        $this->RegisterPropertyFloat('PowerFactorMin', 0.9);
        $this->RegisterPropertyFloat('EERMinPower', 10.0);
        $this->RegisterPropertyFloat('EERMin', 0.0);
        $this->RegisterPropertyFloat('PlausibilityMax', 10.0);
        $this->RegisterPropertyFloat('SupplyTempMax', 14.0);
        $this->RegisterPropertyFloat('DeltaTMin', 0.8);
        $this->RegisterPropertyFloat('FlowMin', 0.0);
        $this->RegisterPropertyBoolean('MonitorPressure', true);
        $this->RegisterPropertyFloat('PressureTolerance', 0.3);
        $this->RegisterPropertyFloat('TankLevelMin', 75.0);   // HMI: Trockenlaufschutz 65 cm + 10 cm Frühwarnung
        $this->RegisterPropertyFloat('TankLevelMax', 135.0);  // HMI: Überlauf 140 cm − 5 cm Frühwarnung
        $this->RegisterPropertyFloat('TankTempMax', 0.0);
        $this->RegisterPropertyInteger('MaxStartsPerHour', 6);

        // ISO 50001
        $this->RegisterPropertyFloat('MinCoolingActive', 5.0);
        $this->RegisterPropertyFloat('CDDBase', 15.0);
        $this->RegisterPropertyFloat('CO2Factor', 344.0);
        $this->RegisterPropertyFloat('EnergyPrice', 0.0);
        $this->RegisterPropertyFloat('EERTarget', 0.0);
        $this->RegisterPropertyString('BaselineFrom', '2026-06-01');
        $this->RegisterPropertyString('BaselineTo', '2026-11-30');
        $this->RegisterPropertyFloat('BaselineA', 0.0);
        $this->RegisterPropertyFloat('BaselineB', 0.0);
        $this->RegisterPropertyFloat('BaselineC', 0.0);
        $this->RegisterPropertyFloat('BaselineR2', 0.0);
        $this->RegisterPropertyInteger('BaselineN', 0);
        $this->RegisterPropertyBoolean('AutoBaseline', true);

        // interner Zustand
        $this->RegisterAttributeInteger('LastTick', 0);
        $this->RegisterAttributeString('Today', '{}');
        $this->RegisterAttributeString('History', '[]');
        $this->RegisterAttributeString('Pending', '{}');
        $this->RegisterAttributeString('ActiveKeys', '[]');
        $this->RegisterAttributeString('AggStates', '{}');
        $this->RegisterAttributeString('StartLog', '{}');
        $this->RegisterAttributeString('LoopSince', '{}');
        $this->RegisterAttributeString('ActSince', '{}');
        $this->RegisterAttributeInteger('QuarterBlock', 0);
        $this->RegisterAttributeInteger('QuarterStart', 0);
        $this->RegisterAttributeFloat('QuarterEnergy', 0.0);
        $this->RegisterAttributeString('Rolling', '[]');
        $this->RegisterAttributeString('BaselineDone', '');
        $this->RegisterAttributeString('BaselineInfo', '');
        $this->RegisterAttributeString('FactorSig', '');
        $this->RegisterAttributeString('MsgLog', '[]');
        $this->RegisterAttributeString('LogActive', '{}');
        $this->RegisterAttributeString('KMBase', '{}');
        // Kachel mit Detailansichten (HTML-SDK): 0 = Übersicht/Schema umschaltbar, 1 = nur Übersicht, 2 = nur Schema
        $this->RegisterPropertyInteger('TileView', 0);
        $this->RegisterPropertyBoolean('LogSources', true);
        if (method_exists($this, 'SetVisualizationType')) {
            $this->SetVisualizationType(1);
        }

        $this->RegisterTimer('Evaluate', 0, 'KAW_Update($_IPS[\'TARGET\']);');
        $this->RegisterTimer('AutoBaseline', 0, 'KAW_AutoBaseline($_IPS[\'TARGET\']);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->resetCache();

        $this->RegisterMessage(0, IPS_KERNELMESSAGE);

        $this->createProfiles();
        $this->maintainVariables();

        // Nachrichten/Referenzen neu aufbauen
        foreach ($this->GetMessageList() as $senderID => $messages) {
            foreach ($messages as $message) {
                if ($message === VM_UPDATE) {
                    $this->UnregisterMessage($senderID, VM_UPDATE);
                }
            }
        }
        foreach ($this->GetReferenceList() as $ref) {
            $this->UnregisterReference($ref);
        }

        $missing = [];
        $configured = 0;
        foreach ($this->allSourceIDs() as $id) {
            $configured++;
            if (!IPS_VariableExists($id)) {
                $missing[] = $id;
                continue;
            }
            $this->RegisterReference($id);
        }
        // Systemlast: nur die Statusvariablen der Kältemaschinen abonnieren (exakte Startzählung).
        // Pumpen, Lüfter und Störmeldungen werden im Auswertetakt gelesen – sonst startet jede Modbus-Abfrage
        // hunderte PHP-Aufrufe pro Minute.
        foreach ($this->getAggregates() as $a) {
            if ($a['Type'] === self::TYPE_CHILLER && $a['VariableID'] > 0 && IPS_VariableExists($a['VariableID'])) {
                $this->RegisterMessage($a['VariableID'], VM_UPDATE);
            }
        }

        if ($this->ReadPropertyBoolean('EnableArchive')) {
            $this->enableLogging();
        }

        // Umrechnungsfaktoren geändert -> gespeicherte Tageswerte sind in falschen Einheiten: Historie neu aufbauen
        $sig = json_encode([$this->ReadPropertyFloat('EnergyCounterFactor'), $this->ReadPropertyFloat('ActivePowerFactor'),
            $this->ReadPropertyFloat('ChillerPowerFactor'), $this->ReadPropertyFloat('ChillerCounterFactor')]);
        $oldSig = $this->ReadAttributeString('FactorSig');
        $this->WriteAttributeString('FactorSig', $sig);
        $rebuild = $oldSig !== '' && $oldSig !== $sig;

        $this->SetTimerInterval('Evaluate', max(10, $this->ReadPropertyInteger('UpdateInterval')) * 1000);
        // automatische Baseline: kurz nach dem Start prüfen, solange sie für den eingestellten Zeitraum noch fehlt
        $this->SetTimerInterval('AutoBaseline', ($this->ReadPropertyBoolean('AutoBaseline') && !$this->baselineDone()) ? 60 * 1000 : 0);

        if ($configured === 0) {
            $this->SetStatus(201);
        } elseif (count($missing) > 0) {
            $this->SendDebug('Fehlende Variablen', implode(', ', $missing), 0);
            $this->SetStatus(202);
        } else {
            $this->SetStatus(102);
        }

        if (IPS_GetKernelRunlevel() === KR_READY) {
            if ($rebuild) {
                $this->LogMessage('Umrechnungsfaktoren geändert – Historie wird neu aufgebaut: ' . $this->rebuildFromArchive(), KL_NOTIFY);
            }
            $this->Update();
        }
    }

    /**
     * Verwirft die gespeicherte Tageshistorie und den laufenden Tag und übernimmt die Tageswerte neu aus dem Archiv
     * (z. B. nach Änderung eines Umrechnungsfaktors). Die automatische Baseline wird danach neu berechnet.
     */
    public function RebuildHistory(): string
    {
        $this->resetCache();
        $msg = $this->rebuildFromArchive();
        $this->Update();
        return $msg;
    }

    /**
     * Erkennt W/Wh-Quellen bei Faktor 1 (bestehende Instanzen aus älteren Versionen): eine Leistung über 1.000 kW
     * (Pumpen + Steuerung) bzw. 3.000 kW (je Kältemaschine) ist in dieser Anlage ausgeschlossen. Dann werden Leistungs- und
     * Zählerfaktor auf 0,001 gesetzt; ApplyChanges baut daraufhin die Historie neu auf und berechnet die Baseline neu.
     */
    private function autoUnits(): bool
    {
        $set = [];
        if ($this->ReadPropertyFloat('ActivePowerFactor') == 1.0) {
            $raw = $this->read('ActivePowerID');
            if ($raw !== null && $raw > 1000) {
                $set['ActivePowerFactor'] = 0.001;
                if ($this->ReadPropertyFloat('EnergyCounterFactor') == 1.0) {
                    $set['EnergyCounterFactor'] = 0.001;
                }
            }
        }
        if ($this->ReadPropertyFloat('ChillerPowerFactor') == 1.0) {
            foreach ($this->getAggregates() as $a) {
                if ($a['Type'] === self::TYPE_CHILLER && $a['PowerID'] > 0 && ($raw = $this->readID($a['PowerID'])) !== null && $raw > 3000) {
                    $set['ChillerPowerFactor'] = 0.001;
                    if ($this->ReadPropertyFloat('ChillerCounterFactor') == 1.0) {
                        $set['ChillerCounterFactor'] = 0.001;
                    }
                    break;
                }
            }
        }
        if (count($set) === 0) {
            return false;
        }
        foreach ($set as $k => $v) {
            IPS_SetProperty($this->InstanceID, $k, $v);
        }
        $this->LogMessage('Einheiten W/Wh erkannt – Faktoren auf 0,001 gesetzt: ' . implode(', ', array_keys($set)), KL_NOTIFY);
        IPS_ApplyChanges($this->InstanceID);
        return true;
    }

    private function rebuildFromArchive(): string
    {
        $this->WriteAttributeString('History', '[]');
        $this->WriteAttributeString('Today', '{}');
        $this->WriteAttributeString('Rolling', '[]');
        $this->WriteAttributeInteger('QuarterBlock', 0);
        $this->WriteAttributeInteger('QuarterStart', 0);
        $this->WriteAttributeFloat('QuarterEnergy', 0.0);
        $this->cache = [];
        $from = strtotime('today') - 400 * 86400;
        $bFrom = $this->ReadPropertyString('BaselineFrom');
        if ($this->isDate($bFrom)) {
            $from = min($from, strtotime($bFrom));
        }
        $msg = $this->importArchive($from, strtotime('today'));
        if ($this->ReadPropertyBoolean('AutoBaseline')) {
            $this->WriteAttributeString('BaselineDone', '');
            $this->WriteAttributeString('BaselineInfo', 'Neuberechnung nach Neuaufbau der Historie');
            $this->SetTimerInterval('AutoBaseline', 60 * 1000);
            $msg .= ' Baseline wird in 1 min automatisch neu berechnet.';
        } else {
            $msg .= ' Bitte „Baseline berechnen“ ausführen.';
        }
        return $msg;
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        $this->resetCache();
        if ($Message === IPS_KERNELMESSAGE && $Data[0] === KR_READY) {
            $this->Update();
            return;
        }
        if ($Message !== VM_UPDATE) {
            return;
        }
        if (empty($Data[1])) {
            return; // Wert unverändert (zyklische Modbus-Aktualisierung) -> nichts zu tun
        }
        foreach ($this->getAggregates() as $i => $a) {
            if ($a['VariableID'] === $SenderID) {
                [$running] = $this->decodeStatus($Data[0]);
                $this->processAggState($i, $running);
            }
        }
        $this->Update(); // Kältemaschine hat geschaltet -> sofort neu bewerten
    }

    // =====================================================================
    // Öffentliche Funktionen (KAW_*)
    // =====================================================================

    /** Führt die komplette Auswertung aus. */
    public function Update(): void
    {
        if (!@$this->GetIDForIdent('Status')) {
            return;
        }
        $this->resetCache();
        if ($this->autoUnits()) {
            return; // Faktoren korrigiert -> ApplyChanges baut Historie neu auf und wertet aus
        }

        $now = time();
        $interval = max(10, $this->ReadPropertyInteger('UpdateInterval'));
        $last = $this->ReadAttributeInteger('LastTick');
        $dt = $last > 0 ? $now - $last : 0;
        if ($dt <= 0 || $dt > max(900, 3 * $interval)) {
            $dt = 0; // Lücke (Neustart, Pause) -> nicht integrieren
        }
        $this->WriteAttributeInteger('LastTick', $now);

        $counter = $this->readScaled('EnergyCounterID', 'EnergyCounterFactor');
        $failures = $this->read('PowerFailuresID');
        $today = $this->loadToday($now, $counter, $failures);

        $issues = [];

        // ---------------- Kommunikation ----------------
        $timeout = max(30, $this->ReadPropertyInteger('CommTimeout'));
        $oniAge = $this->ageOf('CommCheckID', 'VariableUpdated', $now);
        $emuAge = $this->ageOf('ActivePowerID', 'VariableUpdated', $now);
        $oniFault = $oniAge !== null && $oniAge > $timeout;
        $emuFault = $emuAge !== null && $emuAge > $timeout;
        $this->setValueIfChanged('CommONI', $oniFault);
        $this->setValueIfChanged('CommEMU', $emuFault);
        if ($oniFault) {
            $this->addIssue($issues, 'comm_oni', self::L_FAULT, sprintf('Kommunikation ONI gestört (seit %d s keine Aktualisierung)', $oniAge));
        }
        if ($emuFault) {
            $this->addIssue($issues, 'comm_emu', self::L_FAULT, sprintf('Kommunikation EMU gestört (keine Aktualisierung seit %d s)', $emuAge));
        }
        $today['dts'] += $dt;
        if (!$oniFault && !$emuFault) {
            $today['cov'] += $dt;
        }

        // ---------------- Elektrisch: EMU = Pumpen + Steuerung (Nebenverbraucher) ----------------
        $pAux = $this->readScaled('ActivePowerID', 'ActivePowerFactor');
        if ($pAux !== null && $pAux > 1000) {
            $this->addIssue($issues, 'unit_emu', self::L_WARN, sprintf('Leistung Pumpen + Steuerung %s kW unplausibel – Faktor Wirkleistung prüfen (W → kW = 0,001)', number_format($pAux, 0, ',', '.')));
        }
        foreach ($this->getAggregates() as $i => $a) {
            if ($a['Type'] === self::TYPE_CHILLER && ($p = $this->aggPower($a)) !== null && $p > 3000) {
                $this->addIssue($issues, 'unit_km_' . $i, self::L_WARN, sprintf('Leistung %s %s kW unplausibel – Faktor Leistung Kältemaschinen prüfen (W → kW = 0,001)', $this->aggTitle($a), number_format($p, 0, ',', '.')));
            }
        }
        if ($pAux !== null && $dt > 0) {
            $today['eli'] += max(0.0, $pAux) * $dt / 3600;
        }
        $this->evaluateGrid($issues, $pAux, $failures, $today);

        // ---------------- Kälteleistung ----------------
        $c = $this->ReadPropertyFloat('HeatCapacity');
        $qTotal = $this->read('CoolingTotalID');
        $qLeft = $this->read('CoolingLeftID');
        $qRight = $this->read('CoolingRightID');
        $measured = $qTotal;
        if ($measured === null && ($qLeft !== null || $qRight !== null)) {
            $measured = ($qLeft ?? 0.0) + ($qRight ?? 0.0);
        }
        $calc = null;
        foreach ([['FlowLeftID', 'DeltaTLeftID'], ['FlowRightID', 'DeltaTRightID']] as [$fp, $tp]) {
            $flow = $this->read($fp);
            $dT = $this->read($tp);
            if ($flow !== null && $dT !== null) {
                $calc = ($calc ?? 0.0) + $flow * abs($dT) * $c;
            }
        }
        $cooling = max(0.0, (float) ($measured ?? $calc ?? 0.0));
        $this->setValueIfChanged('CoolingPower', $cooling);
        $this->setValueIfChanged('CoolingPowerCalc', round((float) ($calc ?? 0.0), 1));
        $deviation = 0.0;
        if ($measured !== null && $calc !== null && $measured > 20) {
            $deviation = ($calc - $measured) / $measured * 100;
            if (abs($deviation) > $this->ReadPropertyFloat('PlausibilityMax')) {
                $this->addIssue($issues, 'plaus', self::L_INFO, sprintf('Kälteleistung unplausibel: gemessen %s kW, berechnet %s kW (%+.1f %%) – Durchfluss-/Temperaturfühler prüfen', $this->fmt($measured, 0), $this->fmt($calc, 0), $deviation));
            }
        }
        $this->setValueIfChanged('CoolingPowerDeviation', round($deviation, 1));

        if ($dt > 0) {
            $e = $cooling * $dt / 3600;
            $today['th'] += $e;
            $this->setValueIfChanged('CoolTotal', $this->GetValue('CoolTotal') + $e);
        }

        // Außentemperatur (zeitgewichtet)
        $tOut = $this->read('OutdoorTempID');
        if ($tOut !== null && $dt > 0) {
            $today['tw'] += $tOut * $dt;
            $today['tdt'] += $dt;
        }

        // ---------------- Aggregate ----------------
        [$chillersRunning, $chillersTotal, $fansRunning, $fansKnown, $pGen, $aggInfo] = $this->evaluateAggregates($issues, $today, $dt, $now);
        $this->setValueIfChanged('ActiveChillers', $chillersRunning);
        $this->setValueIfChanged('PumpsRunning', count(array_filter($aggInfo, static fn ($x) => $x['type'] === self::TYPE_PUMP && $x['state'] === 'on')));
        $this->setValueIfChanged('FansRunning', count(array_filter($aggInfo, static fn ($x) => $x['type'] === self::TYPE_FAN && $x['state'] === 'on')));

        // ---------------- EER Erzeugung / System-EER ----------------
        $pTotal = max(0.0, (float) ($pAux ?? 0.0)) + max(0.0, (float) ($pGen ?? 0.0));
        $this->setValueIfChanged('ElectricPowerAux', round((float) ($pAux ?? 0.0), 2));
        $this->setValueIfChanged('ElectricPowerGen', round((float) ($pGen ?? 0.0), 2));
        $this->setValueIfChanged('ElectricPower', round($pTotal, 2));
        $this->evaluateQuarterHour($now, $pTotal, $dt, $today);

        $eerSys = 0.0;
        $eerSysWhy = '';
        if ($pAux === null) {
            $eerSysWhy = 'Wirkleistung EMU fehlt';
        } elseif ($pAux > 1000) {
            $eerSysWhy = 'Faktor Wirkleistung EMU prüfen';
        } elseif ($cooling <= 0) {
            $eerSysWhy = 'keine Kälteleistung';
        } elseif ($pTotal < $this->ReadPropertyFloat('EERMinPower')) {
            $eerSysWhy = 'Strom unter ' . $this->fmt($this->ReadPropertyFloat('EERMinPower'), 0) . ' kW';
        }
        if ($pTotal >= $this->ReadPropertyFloat('EERMinPower') && $cooling > 0) {
            $eerSys = $cooling / $pTotal;
            $eerMin = $this->ReadPropertyFloat('EERMin');
            if ($eerMin > 0 && $eerSys < $eerMin) {
                $this->addIssue($issues, 'eer_low', self::L_WARN, sprintf('System-EER %s unter Grenzwert %s', $this->fmt($eerSys, 2), $this->fmt($eerMin, 2)));
            }
        }
        $eerGen = ($pGen !== null && $pGen >= $this->ReadPropertyFloat('MinChillerPower') && $cooling > 0) ? $cooling / $pGen : 0.0;
        $this->setValueIfChanged('EER', round($eerSys, 2));
        $this->setValueIfChanged('EERGen', round($eerGen, 2));

        // gleitender 15-min-Mittelwert (energiegewichtet)
        $roll = json_decode($this->ReadAttributeString('Rolling'), true) ?: [];
        if ($dt > 0) {
            $roll[] = [$now, $cooling * $dt, $pTotal * $dt, (float) ($pGen ?? 0.0) * $dt];
        }
        $roll = array_values(array_filter($roll, static fn ($r) => $r[0] > $now - 900));
        $this->WriteAttributeString('Rolling', json_encode($roll));
        $sq = array_sum(array_column($roll, 1));
        $st = array_sum(array_column($roll, 2));
        $sg = array_sum(array_column($roll, 3));
        $this->setValueIfChanged('EERSys15', round($st > 0 ? $sq / $st : 0.0, 2));
        $this->setValueIfChanged('EERGen15', round(($pGen !== null && $sg > 0) ? $sq / $sg : 0.0, 2));

        // ---------------- Betriebsart / Freikühlung ----------------
        $fanCount = 0.0;
        foreach (['FreeCoolerFans1ID', 'FreeCoolerFans2ID'] as $p) {
            $v = $this->read($p);
            if ($v !== null) {
                $fansKnown = true;
                $fanCount += $v;
            }
        }
        $freeActive = $fansKnown ? ($fanCount + $fansRunning) > 0 : null;
        $minActive = $this->ReadPropertyFloat('MinCoolingActive');
        if ($chillersTotal === 0) {
            $mode = $cooling >= $minActive ? self::MODE_CHILLER : self::MODE_IDLE;
        } elseif ($chillersRunning === 0) {
            $mode = $cooling >= $minActive ? self::MODE_FREE : self::MODE_IDLE;
        } elseif ($freeActive === true) {
            $mode = self::MODE_MIXED;
        } else {
            $mode = self::MODE_CHILLER;
        }
        $this->setValueIfChanged('Mode', $mode);
        if ($dt > 0) {
            $today['mh'][$mode] = ($today['mh'][$mode] ?? 0.0) + $dt / 3600;
            if ($mode === self::MODE_FREE) {
                $today['fc'] += $cooling * $dt / 3600;
            }
        }

        // ---------------- Hydraulik ----------------
        $this->evaluateHydraulics($issues, $now, $chillersRunning, $cooling);

        // ---------------- Störmeldungen ----------------
        $collective = false;
        foreach ($this->getAlarms() as $i => $a) {
            if ($a['VariableID'] <= 0 || !IPS_VariableExists($a['VariableID'])) {
                continue;
            }
            $v = (bool) GetValue($a['VariableID']);
            $active = $a['ActiveOnFalse'] ? !$v : $v;
            if ($active) {
                $collective = true;
                $this->addIssue($issues, 'alarm_' . $a['VariableID'], self::L_FAULT, $a['Name']);
            }
        }

        // ---------------- Grenzwertüberwachung (zusätzliche Messwerte) ----------------
        foreach ($this->getLimits() as $l) {
            if ($l['VariableID'] <= 0 || !IPS_VariableExists($l['VariableID'])) {
                continue;
            }
            $v = (float) GetValue($l['VariableID']);
            if ($l['Min'] != 0.0 && $v < $l['Min']) {
                $this->addIssue($issues, 'limit_min_' . $l['VariableID'], $l['Level'], sprintf('%s: %s unter Grenzwert %s', $l['Name'], $this->fmt($v, 1), $this->fmt($l['Min'], 1)));
            }
            if ($l['Max'] != 0.0 && $v > $l['Max']) {
                $this->addIssue($issues, 'limit_max_' . $l['VariableID'], $l['Level'], sprintf('%s: %s über Grenzwert %s', $l['Name'], $this->fmt($v, 1), $this->fmt($l['Max'], 1)));
            }
        }

        // ---------------- Tageswerte / ISO 50001 ----------------
        $this->WriteAttributeString('Today', json_encode($today));
        $day = $this->dayRecord($today, $counter, $now, false);
        $this->updateDayVariables($day);
        $periods = $this->updateEnPI($issues, $day, $now);

        // ---------------- Status ----------------
        $confirmed = $this->debounce($issues, $now);
        $this->logIssues($confirmed, $now);
        $level = self::L_OK;
        foreach ($confirmed as $issue) {
            $level = max($level, $issue[0]);
            if ($issue[0] === self::L_FAULT) {
                $collective = true;
            }
        }
        $this->setValueIfChanged('CollectiveFault', $collective);
        $this->setValueIfChanged('Status', $level);
        $lines = [];
        uasort($confirmed, static fn ($a, $b) => $b[0] <=> $a[0]);
        foreach ($confirmed as $issue) {
            $lines[] = '[' . self::LEVEL_TEXT[$issue[0]] . '] ' . $issue[1];
        }
        $this->setValueIfChanged('Messages', count($lines) ? implode("\n", $lines) : 'Keine Meldungen');
        $this->handleNotifications($confirmed, $level);
        $tileData = [
            'now' => $now, 'level' => $level, 'mode' => $mode, 'issues' => $confirmed, 'periods' => $periods, 'aggs' => $aggInfo,
            'pAux' => $pAux, 'pGen' => $pGen, 'eerSys' => $eerSys, 'eerSysWhy' => $eerSysWhy, 'eerGen' => $eerGen,
            'qLeft' => $qLeft, 'qRight' => $qRight, 'cooling' => $cooling, 'kmEnergy' => $this->chillerEnergy($now),
        ];
        $ov = $this->buildTile($tileData);
        $sc = $this->buildSchema($tileData);
        $km = $this->buildChillers($tileData);
        $push = [];
        if ($km !== (string) @$this->GetValue('Chillers')) {
            $push['km'] = $km;
        }
        if ($ov !== (string) @$this->GetValue('Overview')) {
            $push['ov'] = $ov;
        }
        if ($sc !== (string) @$this->GetValue('Schema')) {
            $push['sc'] = $sc;
        }
        $this->setValueIfChanged('Overview', $ov);
        $this->setValueIfChanged('Schema', $sc);
        $this->setValueIfChanged('Chillers', $km);
        if (count($push)) {
            // geöffnete Kacheln (HTML-SDK) aktualisieren
            $push['t'] = 'v';
            $this->pushVisu((string) json_encode($push, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
        }
    }

    /** Setzt Gesamtzähler (Kälteenergie, Betriebsstunden, Starts) zurück. Historie bleibt erhalten. */
    public function ResetTotals(): void
    {
        $this->setValueIfChanged('CoolTotal', 0.0);
        foreach ($this->getAggregates() as $i => $a) {
            if (!$this->hasIdent("A{$i}_Hours")) {
                continue;
            }
            if ($a['HoursID'] <= 0) {
                $this->setValueIfChanged("A{$i}_Hours", 0.0);
            }
            $this->setValueIfChanged("A{$i}_StartsTotal", 0);
        }
    }

    /** Setzt die Betriebsstunden eines Aggregats (Index ab 1, Reihenfolge wie in der Liste). */
    public function SetOperatingHours(int $Index, float $Hours): void
    {
        $i = $Index - 1;
        if (!$this->hasIdent("A{$i}_Hours")) {
            throw new Exception('Aggregat ' . $Index . ' existiert nicht oder hat keine Variable');
        }
        $this->setValueIfChanged("A{$i}_Hours", $Hours);
    }

    /** Liefert die Tageshistorie als JSON. */
    public function GetHistory(): string
    {
        return $this->ReadAttributeString('History');
    }

    /**
     * Übernimmt Tageswerte der letzten $Days Tage aus dem Archiv (Strom, Kälteleistung, Außentemperatur),
     * damit sofort eine Baseline gebildet werden kann. Bereits vorhandene Tage werden nicht überschrieben.
     */
    public function ImportHistory(int $Days): string
    {
        $msg = $this->importArchive(strtotime('today') - max(1, $Days) * 86400, strtotime('today'));
        $this->Update();
        return $msg;
    }

    /** Übernimmt Tageswerte aus dem Archiv für [$start, $end) – ohne Neuauswertung. */
    private function importArchive(int $start, int $end): string
    {
        $aid = $this->archiveID();
        if ($aid === 0) {
            return 'Kein Archiv gefunden.';
        }
        $el = $this->archiveDaily($aid, $this->ReadPropertyInteger('EnergyCounterID'), $start, $end, true);
        $f = $this->ReadPropertyFloat('EnergyCounterFactor');
        foreach ($el as $d => $v) {
            $el[$d] = $v * $f;
        }
        $th = $this->archiveDaily($aid, $this->ReadPropertyInteger('CoolingTotalID'), $start, $end, false);
        if (count($th) === 0) {
            $l = $this->archiveDaily($aid, $this->ReadPropertyInteger('CoolingLeftID'), $start, $end, false);
            $r = $this->archiveDaily($aid, $this->ReadPropertyInteger('CoolingRightID'), $start, $end, false);
            foreach (array_unique(array_merge(array_keys($l), array_keys($r))) as $d) {
                $th[$d] = ($l[$d] ?? 0.0) + ($r[$d] ?? 0.0);
            }
        }
        $t = $this->archiveDaily($aid, $this->ReadPropertyInteger('OutdoorTempID'), $start, $end, false);
        $base = $this->ReadPropertyFloat('CDDBase');

        // Kältemaschinen: Zähler (Tagesdifferenz) oder Leistung (Tagesmittel × 24 h)
        $ela = [];
        foreach ($this->getAggregates() as $a) {
            if ($a['Type'] !== self::TYPE_CHILLER) {
                continue;
            }
            $daily = [];
            if ($a['CounterID'] > 0) {
                foreach ($this->archiveDaily($aid, $a['CounterID'], $start, $end, true) as $d => $v) {
                    $daily[$d] = $v * $this->ReadPropertyFloat('ChillerCounterFactor');
                }
            }
            if (count($daily) === 0 && $a['PowerID'] > 0) {
                foreach ($this->archiveDaily($aid, $a['PowerID'], $start, $end, false) as $d => $v) {
                    $daily[$d] = $v * 24 * $this->ReadPropertyFloat('ChillerPowerFactor');
                }
            }
            foreach ($daily as $d => $v) {
                $ela[$d] = ($ela[$d] ?? 0.0) + max(0.0, $v);
            }
        }

        $history = $this->loadHistory();
        $known = array_flip(array_column($history, 'd'));
        $added = 0;
        $completed = 0;
        foreach (array_unique(array_merge(array_keys($el), array_keys($ela), array_keys($th))) as $d) {
            if (isset($known[$d])) {
                // Bereits vorhandene Archiv-Tage ergänzen (z. B. Kältemaschinen-Zähler erst später archiviert)
                $k = $known[$d];
                $r = $history[$k];
                if (($r['src'] ?? '') !== 'archiv') {
                    continue;
                }
                $changed = false;
                foreach (['eln' => $el[$d] ?? null, 'ela' => $ela[$d] ?? null] as $f => $v) {
                    if (($r[$f] ?? null) === null && $v !== null) {
                        $r[$f] = round(max(0.0, $v), 2);
                        $changed = true;
                    }
                }
                if (($r['th'] ?? null) === null && isset($th[$d])) {
                    $r['th'] = round(max(0.0, $th[$d]) * 24, 2);
                    $changed = true;
                }
                if ($changed) {
                    $r['el'] = ($r['eln'] !== null || $r['ela'] !== null) ? round((float) $r['eln'] + (float) $r['ela'], 2) : null;
                    $history[$k] = $r;
                    $completed++;
                }
                continue;
            }
            $tavg = $t[$d] ?? null;
            $eln = isset($el[$d]) ? max(0.0, $el[$d]) : null;
            $ea = $ela[$d] ?? null;
            $history[] = [
                'd'      => $d,
                'el'     => ($eln !== null || $ea !== null) ? round((float) $eln + (float) $ea, 2) : null,
                'eln'    => $eln !== null ? round($eln, 2) : null,
                'ela'    => $ea !== null ? round($ea, 2) : null,
                'th'     => isset($th[$d]) ? round(max(0.0, $th[$d]) * 24, 2) : null,
                'fc'     => null,
                'tavg'   => $tavg !== null ? round($tavg, 2) : null,
                'cdd'    => $tavg !== null ? round(max(0.0, $tavg - $base), 2) : null,
                'p15'    => null,
                'cov'    => null,
                'run'    => null,
                'starts' => null,
                'mh'     => null,
                'src'    => 'archiv',
            ];
            $added++;
        }
        $this->storeHistory($history);
        return sprintf('%d Tage aus dem Archiv übernommen, %d ergänzt (Pumpen+Steuerung: %d, Kältemaschinen: %d, Kälte: %d, Temperatur: %d Tage gefunden).', $added, $completed, count($el), count($ela), count($th), count($t));
    }

    /**
     * Berechnet die Energie-Baseline (ISO 50006) per linearer Regression über den Zeitraum
     * BaselineFrom..BaselineTo:  Strom/Tag = a + b · Kälteenergie/Tag + c · Kühlgradtage
     * und speichert a, b, c, R² und n in der Konfiguration.
     */
    public function CalculateBaseline(): string
    {
        $this->resetCache();
        $from = $this->ReadPropertyString('BaselineFrom');
        $to = $this->ReadPropertyString('BaselineTo');
        if (!$this->isDate($from) || !$this->isDate($to) || $from > $to) {
            return 'Bitte Baseline-Zeitraum (Von/Bis, Format JJJJ-MM-TT) korrekt angeben.';
        }
        $needGen = $this->chillerMetersConfigured();
        $rows = [];
        foreach ($this->loadHistory() as $r) {
            if ($r['d'] >= $from && $r['d'] <= $to && $r['el'] !== null && $r['th'] !== null && $r['el'] > 0
                && (!$needGen || ($r['ela'] ?? null) !== null)) {
                $rows[] = $r;
            }
        }
        if (count($rows) < 10) {
            return sprintf('Zu wenige Tage im Baseline-Zeitraum (%d, mindestens 10)%s. Ggf. zuerst „Historie aus Archiv übernehmen“.',
                count($rows), $needGen ? ' mit Strom der Kältemaschinen' : '');
        }

        $y = array_map(static fn ($r) => (float) $r['el'], $rows);
        $withCdd = true;
        $coef = $this->ols($rows, $y, true);
        if ($coef === null) {
            $withCdd = false;
            $coef = $this->ols($rows, $y, false);
        }
        if ($coef === null) {
            return 'Regression nicht lösbar (Daten ohne Streuung?).';
        }
        [$a, $b, $cc] = $coef;

        $mean = array_sum($y) / count($y);
        $ssTot = 0.0;
        $ssRes = 0.0;
        foreach ($rows as $k => $r) {
            $pred = $a + $b * $r['th'] + $cc * (float) ($r['cdd'] ?? 0.0);
            $ssRes += ($y[$k] - $pred) ** 2;
            $ssTot += ($y[$k] - $mean) ** 2;
        }
        $r2 = $ssTot > 0 ? 1 - $ssRes / $ssTot : 0.0;

        // als erledigt markieren, bevor ApplyChanges den Auto-Timer neu setzt
        $this->WriteAttributeString('BaselineDone', $this->baselineKey());
        $this->WriteAttributeString('BaselineInfo', sprintf('%s: %d Tage, R² %s', date('d.m.Y H:i'), count($rows), $this->fmt($r2, 3)));
        IPS_SetProperty($this->InstanceID, 'BaselineA', round($a, 3));
        IPS_SetProperty($this->InstanceID, 'BaselineB', round($b, 6));
        IPS_SetProperty($this->InstanceID, 'BaselineC', round($cc, 3));
        IPS_SetProperty($this->InstanceID, 'BaselineR2', round($r2, 3));
        IPS_SetProperty($this->InstanceID, 'BaselineN', count($rows));
        IPS_ApplyChanges($this->InstanceID);

        $msg = sprintf(
            "Baseline berechnet aus %d Tagen:\nStrom/Tag = %s kWh + %s × Kälteenergie/Tag%s\nR² = %s",
            count($rows),
            $this->fmt($a, 1),
            $this->fmt($b, 4),
            $withCdd ? ' + ' . $this->fmt($cc, 1) . ' kWh × Kühlgradtage' : ' (Kühlgradtage ohne Streuung, nicht berücksichtigt)',
            $this->fmt($r2, 3)
        );
        if ($r2 < 0.75) {
            $msg .= "\nHinweis: R² < 0,75 – ISO 50006 empfiehlt, das Modell bzw. die relevanten Variablen zu prüfen.";
        }
        return $msg;
    }

    /**
     * Automatische Baseline: nach Ablauf des Baseline-Zeitraums (Standard Juni–November 2026) werden die Tageswerte
     * aus dem Archiv übernommen und die Regression berechnet – einmalig je Zeitraum. Voraussetzung: der Strom der
     * Kältemaschinen ist in der Aggregate-Liste eingetragen und für den Zeitraum archiviert.
     */
    public function AutoBaseline(): void
    {
        $this->resetCache();
        $this->SetTimerInterval('AutoBaseline', 0);
        if (!$this->ReadPropertyBoolean('AutoBaseline') || $this->baselineDone()) {
            return;
        }
        $from = $this->ReadPropertyString('BaselineFrom');
        $to = $this->ReadPropertyString('BaselineTo');
        $retry = 24 * 3600 * 1000;
        if (!$this->isDate($from) || !$this->isDate($to) || $from > $to) {
            $this->WriteAttributeString('BaselineInfo', 'Baseline-Zeitraum ungültig.');
            return;
        }
        if (date('Y-m-d') <= $to) {
            $this->WriteAttributeString('BaselineInfo', 'Wartet auf Ende des Baseline-Zeitraums (' . $to . ').');
            $this->SetTimerInterval('AutoBaseline', $retry);
            return;
        }
        if (!$this->chillerMetersConfigured()) {
            $msg = 'Automatische Baseline wartet: Leistung/Zähler der Kältemaschinen in der Aggregate-Liste eintragen.';
            $this->WriteAttributeString('BaselineInfo', $msg);
            $this->LogMessage($msg, KL_WARNING);
            $this->SetTimerInterval('AutoBaseline', $retry);
            return;
        }
        $import = $this->importArchive(strtotime($from), strtotime($to) + 86400);
        $this->SendDebug('AutoBaseline', $import, 0);
        $result = $this->CalculateBaseline();
        if ($this->baselineDone()) {
            $this->LogMessage('Baseline automatisch berechnet (' . $from . ' bis ' . $to . '): ' . str_replace("\n", ' | ', $result), KL_NOTIFY);
            $this->Update();
        } else {
            $this->WriteAttributeString('BaselineInfo', 'Fehlgeschlagen: ' . $result);
            $this->LogMessage('Automatische Baseline fehlgeschlagen: ' . $result . ' (' . $import . ')', KL_WARNING);
            $this->SetTimerInterval('AutoBaseline', $retry);
        }
    }

    /** Status der Baseline-Berechnung als Text. */
    public function GetBaselineInfo(): string
    {
        $info = $this->ReadAttributeString('BaselineInfo');
        return ($this->baselineDone() ? 'Berechnet – ' : 'Offen – ') . ($info !== '' ? $info : 'noch nicht gelaufen');
    }

    /** Exportiert die Tageshistorie als CSV in ein Medienobjekt unterhalb der Instanz und gibt den Inhalt zurück. */
    public function ExportCSV(): string
    {
        $rows = $this->loadHistory();
        $today = json_decode($this->ReadAttributeString('Today'), true);
        if (is_array($today) && isset($today['d'])) {
            $rows[] = $this->dayRecord($today, $this->readScaled('EnergyCounterID', 'EnergyCounterFactor'), time(), false);
        }
        [$a, $b, $c, $active] = $this->baseline();
        $co2 = $this->ReadPropertyFloat('CO2Factor') / 1000;
        $price = $this->ReadPropertyFloat('EnergyPrice');

        $head = ['Datum', 'Strom gesamt kWh', 'Strom Kältemaschinen kWh', 'Strom Pumpen+Steuerung kWh', 'Kälteenergie kWh',
            'EER Erzeugung', 'System-EER', 'Anteil Pumpen %', 'spez. Strom kWh/MWh', 'Freikühlung kWh', 'Außentemp. Mittel °C',
            'Kühlgradtage Kd', '15-min-Spitze kW', 'Datenabdeckung %', 'Laufzeit KM h', 'Starts KM', 'Lüfterlaufzeit Freikühler h', 'Stillstand h', 'Freikühlung h',
            'Mischbetrieb h', 'KM-Betrieb h', 'CO2 kg', 'Kosten EUR', 'Baseline kWh', 'Abweichung kWh', 'Quelle'];
        $out = [implode(';', $head)];
        foreach ($rows as $r) {
            $el = $r['el'];
            $th = $r['th'];
            $exp = ($active && $th !== null) ? $a + $b * $th + $c * (float) ($r['cdd'] ?? 0.0) : null;
            $out[] = implode(';', [
                $r['d'],
                $this->csv($el, 1),
                $this->csv($r['ela'] ?? null, 1),
                $this->csv($r['eln'] ?? null, 1),
                $this->csv($th, 1),
                $this->csv((($r['ela'] ?? 0) > 0 && $th !== null) ? $th / $r['ela'] : null, 2),
                $this->csv(($el > 0 && $th !== null) ? $th / $el : null, 2),
                $this->csv((($r['ela'] ?? null) !== null && $el > 0) ? ($r['eln'] ?? 0) / $el * 100 : null, 1),
                $this->csv(($th > 0 && $el !== null) ? $el / $th * 1000 : null, 1),
                $this->csv($r['fc'], 1),
                $this->csv($r['tavg'], 1),
                $this->csv($r['cdd'], 1),
                $this->csv($r['p15'], 1),
                $this->csv($r['cov'], 1),
                $this->csv($r['run'], 2),
                $this->csv($r['starts'], 0),
                $this->csv($r['fanh'] ?? null, 2),
                $this->csv($r['mh'][0] ?? null, 2),
                $this->csv($r['mh'][1] ?? null, 2),
                $this->csv($r['mh'][2] ?? null, 2),
                $this->csv($r['mh'][3] ?? null, 2),
                $this->csv($el !== null ? $el * $co2 : null, 1),
                $this->csv(($el !== null && $price > 0) ? $el * $price : null, 2),
                $this->csv($exp, 1),
                $this->csv(($exp !== null && $el !== null) ? $el - $exp : null, 1),
                $r['src'] ?? 'live',
            ]);
        }
        $csv = "\xEF\xBB\xBF" . implode("\r\n", $out) . "\r\n";

        $mid = @IPS_GetObjectIDByIdent('EnPIExport', $this->InstanceID);
        if (!$mid) {
            $mid = IPS_CreateMedia(5);
            IPS_SetParent($mid, $this->InstanceID);
            IPS_SetIdent($mid, 'EnPIExport');
            IPS_SetName($mid, 'EnPI-Export (CSV)');
            IPS_SetPosition($mid, 999);
            IPS_SetMediaFile($mid, 'media/Kaelteanlage_EnPI_' . $this->InstanceID . '.csv', false);
        }
        IPS_SetMediaContent($mid, base64_encode($csv));
        return $csv;
    }

    // =====================================================================
    // Auswertungen
    // =====================================================================

    private function evaluateGrid(array &$issues, ?float $pEl, ?float $failures, array &$today): void
    {
        $un = $this->ReadPropertyFloat('NominalVoltage');
        $u = array_values(array_filter([$this->read('VoltageL1ID'), $this->read('VoltageL2ID'), $this->read('VoltageL3ID')], static fn ($v) => $v !== null));
        $uImb = 0.0;
        $uDev = 0.0;
        if (count($u) === 3) {
            foreach ($u as $k => $v) {
                if ($v < 50) {
                    $this->addIssue($issues, 'phase_' . $k, self::L_FAULT, sprintf('Phasenausfall L%d (%s V)', $k + 1, $this->fmt($v, 1)));
                }
            }
            $avg = array_sum($u) / 3;
            if ($avg > 50) {
                $uImb = max(array_map(static fn ($v) => abs($v - $avg), $u)) / $avg * 100;
                if ($uImb > $this->ReadPropertyFloat('VoltageImbalanceMax')) {
                    $this->addIssue($issues, 'u_imb', self::L_WARN, sprintf('Spannungsunsymmetrie %s %%', $this->fmt($uImb, 1)));
                }
            }
            if ($un > 0) {
                $uDev = max(array_map(static fn ($v) => abs($v - $un), $u)) / $un * 100;
                if ($uDev > $this->ReadPropertyFloat('VoltageTolerance') && min($u) >= 50) {
                    $this->addIssue($issues, 'u_dev', self::L_WARN, sprintf('Spannung außerhalb Toleranz (max. Abweichung %s %%)', $this->fmt($uDev, 1)));
                }
            }
        }
        $this->setValueIfChanged('VoltageImbalance', round($uImb, 2));
        $this->setValueIfChanged('VoltageDeviationMax', round($uDev, 2));

        $i = array_values(array_filter([$this->read('CurrentL1ID'), $this->read('CurrentL2ID'), $this->read('CurrentL3ID')], static fn ($v) => $v !== null));
        $iImb = 0.0;
        if (count($i) === 3) {
            $avg = array_sum($i) / 3;
            if ($avg >= $this->ReadPropertyFloat('CurrentImbalanceMinCurrent')) {
                $iImb = max(array_map(static fn ($v) => abs($v - $avg), $i)) / $avg * 100;
                if ($iImb > $this->ReadPropertyFloat('CurrentImbalanceMax')) {
                    $this->addIssue($issues, 'i_imb', self::L_WARN, sprintf('Stromunsymmetrie %s %% – Motor/Verdichter prüfen', $this->fmt($iImb, 1)));
                }
            }
        }
        $this->setValueIfChanged('CurrentImbalance', round($iImb, 2));

        $f = $this->read('FrequencyID');
        if ($f !== null && $f > 0 && abs($f - 50) > $this->ReadPropertyFloat('FrequencyTolerance')) {
            $this->addIssue($issues, 'freq', self::L_WARN, sprintf('Netzfrequenz %s Hz außerhalb Toleranz', $this->fmt($f, 2)));
        }

        $pf = array_values(array_filter([$this->read('PowerFactorL1ID'), $this->read('PowerFactorL2ID'), $this->read('PowerFactorL3ID')], static fn ($v) => $v !== null));
        $pfAvg = count($pf) ? abs(array_sum($pf) / count($pf)) : null;
        if ($pfAvg === null) {
            $s = $this->read('ApparentPowerID');
            if ($pEl !== null && $s !== null && $s > 0) {
                $pfAvg = min(1.0, $pEl / $s);
            }
        }
        $this->setValueIfChanged('PowerFactorAvg', round((float) ($pfAvg ?? 0.0), 3));
        if ($pfAvg !== null && $pEl !== null && $pEl > 10 && $pfAvg < $this->ReadPropertyFloat('PowerFactorMin')) {
            $this->addIssue($issues, 'pf', self::L_INFO, sprintf('Leistungsfaktor cos φ %s niedrig – Blindleistungskompensation prüfen', $this->fmt($pfAvg, 2)));
        }

        $failToday = 0;
        if ($failures !== null && $today['f0'] !== null) {
            $failToday = (int) max(0, round($failures - $today['f0']));
        }
        $this->setValueIfChanged('PowerFailuresToday', $failToday);
        if ($failToday > 0) {
            $this->addIssue($issues, 'pfail', self::L_INFO, sprintf('%d Spannungsausfall/-ausfälle heute', $failToday));
        }
    }

    /** 15-Minuten-Mittelwert der Gesamtleistung (abrechnungsrelevante Lastspitze), aus integrierter Leistung. */
    private function evaluateQuarterHour(int $now, float $pTotal, int $dt, array &$today): void
    {
        $acc = $this->ReadAttributeFloat('QuarterEnergy') + ($dt > 0 ? $pTotal * $dt / 3600 : 0.0);
        $block = intdiv($now, 900);
        $current = $this->ReadAttributeInteger('QuarterBlock');
        if ($current === $block) {
            $this->WriteAttributeFloat('QuarterEnergy', $acc);
            return;
        }
        if ($current > 0) {
            $elapsed = $now - $this->ReadAttributeInteger('QuarterStart');
            if ($elapsed >= 600 && $elapsed <= 1500) {
                $avg = $acc * 3600 / $elapsed;
                $this->setValueIfChanged('Power15', round($avg, 1));
                $today['p15'] = max((float) $today['p15'], $avg);
            }
        }
        $this->WriteAttributeInteger('QuarterBlock', $block);
        $this->WriteAttributeInteger('QuarterStart', $now);
        $this->WriteAttributeFloat('QuarterEnergy', 0.0);
    }

    /** Regelkreise: Abweichung Ist − Soll länger als die eingestellte Zeit außerhalb der Toleranz. */
    private function evaluateLoops(array &$issues, int $now): void
    {
        $since = json_decode($this->ReadAttributeString('LoopSince'), true) ?: [];
        $new = [];
        foreach ($this->getLoops() as $i => $l) {
            $act = $this->readID($l['ActualID']);
            $spRaw = $this->readID($l['SetpointID']);
            if ($act === null || $spRaw === null) {
                continue;
            }
            $sp = $this->scaleRaw($l['SetpointID'], $spRaw, $l['Factor']);
            $dev = $act - $sp;
            $this->setValueIfChanged("LOOP{$i}_Setpoint", round($sp, 2));
            $this->setValueIfChanged("LOOP{$i}_Deviation", round($dev, 2));
            if ($l['Tolerance'] > 0 && abs($dev) > $l['Tolerance']) {
                $t0 = $since[(string) $i] ?? $now;
                $new[(string) $i] = $t0;
                $min = ($now - $t0) / 60;
                if ($min >= $l['Minutes']) {
                    $this->addIssue($issues, 'loop_' . $i, $l['Level'], sprintf('%s: Ist %s weicht %s vom Sollwert %s ab (seit %d min)',
                        $l['Name'], $this->fmt($act, 1), ($dev > 0 ? '+' : '') . $this->fmt($dev, 1), $this->fmt($sp, 1), (int) $min));
                }
            }
        }
        $this->writeAttrIfChanged('LoopSince', json_encode($new));
    }

    /** Stellglieder (Regler-/Mischerausgänge): Meldung, wenn länger als die eingestellte Zeit am Anschlag. */
    private function evaluateActuators(array &$issues, int $now): void
    {
        $since = json_decode($this->ReadAttributeString('ActSince'), true) ?: [];
        $new = [];
        foreach ($this->getActuators() as $i => $a) {
            $raw = $this->readID($a['VariableID']);
            if ($raw === null) {
                continue;
            }
            $v = $this->scaleRaw($a['VariableID'], $raw, $a['Factor']);
            $this->setValueIfChanged("ACT{$i}_Value", round($v, 1));
            if ($a['Threshold'] > 0 && $v >= $a['Threshold']) {
                $t0 = $since[(string) $i] ?? $now;
                $new[(string) $i] = $t0;
                $min = ($now - $t0) / 60;
                if ($min >= $a['Minutes']) {
                    $this->addIssue($issues, 'act_' . $i, $a['Level'], sprintf('%s seit %d min am Anschlag (%s %%)', $a['Name'], (int) $min, $this->fmt($v, 1)));
                }
            }
        }
        $this->writeAttrIfChanged('ActSince', json_encode($new));
    }

    /**
     * Faktor nur auf Integer-Rohwerte anwenden. Liefert die Modbus-Instanz bereits einen skalierten Float
     * (Faktor in der Vorlage gesetzt), wird nicht ein zweites Mal umgerechnet.
     */
    private function scaleRaw(int $id, float $value, float $factor): float
    {
        if ($factor == 0.0 || $factor == 1.0 || $id <= 0 || !IPS_VariableExists($id)) {
            return $value;
        }
        return IPS_GetVariable($id)['VariableType'] === 1 ? $value * $factor : $value;
    }

    private function readID(int $id): ?float
    {
        return ($id > 0 && IPS_VariableExists($id)) ? (float) GetValue($id) : null;
    }

    private function evaluateAggregates(array &$issues, array &$today, int $dt, int $now): array
    {
        $chillersRunning = 0;
        $chillersTotal = 0;
        $fansRunning = 0;
        $fansKnown = false;
        $pGen = null;
        $info = [];
        $maxStarts = $this->ReadPropertyInteger('MaxStartsPerHour');
        $log = json_decode($this->ReadAttributeString('StartLog'), true) ?: [];
        $hoursFactor = $this->ReadPropertyFloat('HoursFactor');
        $minPower = $this->ReadPropertyFloat('MinChillerPower');

        foreach ($this->getAggregates() as $i => $a) {
            if (!$this->aggConfigured($a)) {
                continue; // vorbelegter Eintrag ohne Variable
            }
            $isChiller = $a['Type'] === self::TYPE_CHILLER;
            if ($isChiller) {
                $chillersTotal++;
            }

            // Leistung (nur Kältemaschinen fließen in „EER Erzeugung“ ein)
            $p = $this->aggPower($a);
            if ($isChiller && $p !== null) {
                $pGen = ($pGen ?? 0.0) + max(0.0, $p);
                if ($dt > 0) {
                    $today['ai'][$i] = ($today['ai'][$i] ?? 0.0) + max(0.0, $p) * $dt / 3600;
                }
            }

            // Status: Statuswort, sonst aus der Leistung abgeleitet
            $hasStatus = $a['VariableID'] > 0 && IPS_VariableExists($a['VariableID']);
            if ($hasStatus) {
                [$running, $fault, $locked, $code] = $this->decodeStatus(GetValue($a['VariableID']));
            } elseif ($p !== null) {
                $running = $p >= $minPower;
                [$fault, $locked, $code] = [false, false, $running ? 1 : 0];
            } else {
                if ($isChiller) {
                    $info[] = ['idx' => $i, 'name' => $a['Name'], 'label' => $a['Label'], 'type' => $a['Type'], 'state' => 'unknown', 'p' => null, 'sp' => null];
                }
                continue;
            }
            $this->processAggState($i, $running);
            $this->setValueIfChanged("A{$i}_State", $code);
            $info[] = ['idx' => $i, 'name' => $a['Name'], 'label' => $a['Label'], 'type' => $a['Type'], 'state' => $fault ? 'fault' : ($running ? 'on' : ($locked ? 'locked' : 'off')), 'p' => $p,
                'sp' => $a['SetpointID'] > 0 && $this->hasIdent("A{$i}_Setpoint") ? (float) $this->GetValue("A{$i}_Setpoint") : null];

            if ($running) {
                if ($isChiller) {
                    $chillersRunning++;
                } elseif ($a['Type'] === self::TYPE_FAN) {
                    $fansRunning++;
                }
            }
            if ($a['Type'] === self::TYPE_FAN) {
                $fansKnown = true;
            }

            // SPS-Betriebsstunden nur, wenn plausibel (> 0) – sonst eigene Zählung
            $plcHours = $this->readID($a['HoursID']);
            $usePlc = $plcHours !== null && $plcHours * $hoursFactor >= 1;
            if ($running && $dt > 0) {
                $today['run'][$i] = ($today['run'][$i] ?? 0.0) + $dt / 3600;
                if (!$usePlc) {
                    $this->setValueIfChanged("A{$i}_Hours", round((float) $this->GetValue("A{$i}_Hours") + $dt / 3600, 4));
                }
            }
            if ($usePlc) {
                $this->setValueIfChanged("A{$i}_Hours", round($plcHours * $hoursFactor, 1));
            }
            $this->setValueIfChanged("A{$i}_HoursToday", round((float) ($today['run'][$i] ?? 0.0), 3));
            $this->setValueIfChanged("A{$i}_Power", round((float) ($p ?? 0.0), 2));
            $sp = $this->readID($a['SetpointID']);
            if ($sp !== null) {
                $sp = $this->scaleRaw($a['SetpointID'], $sp, $this->ReadPropertyFloat('ChillerSetpointFactor'));
                $this->setValueIfChanged("A{$i}_Setpoint", round($sp, 1));
            }

            if ($fault) {
                $this->addIssue($issues, 'agg_fault_' . $i, self::L_FAULT, 'Störung ' . $this->aggTitle($a));
            }
            if ($locked) {
                $this->addIssue($issues, 'agg_lock_' . $i, self::L_INFO, $this->aggTitle($a) . ' gesperrt');
            }

            $starts = array_values(array_filter($log[(string) $i] ?? [], static fn ($t) => $t > $now - 3600));
            $log[(string) $i] = $starts;
            if ($maxStarts > 0 && count($starts) > $maxStarts) {
                $this->addIssue($issues, 'agg_cycle_' . $i, self::L_WARN, sprintf('%s taktet (%d Starts in der letzten Stunde)', $this->aggTitle($a), count($starts)));
            }
        }
        $this->writeAttrIfChanged('StartLog', json_encode($log));
        return [$chillersRunning, $chillersTotal, $fansRunning, $fansKnown, $pGen, $info];
    }

    private function aggPower(array $a): ?float
    {
        if ($a['PowerID'] <= 0 || !IPS_VariableExists($a['PowerID'])) {
            return null;
        }
        return (float) GetValue($a['PowerID']) * $this->ReadPropertyFloat('ChillerPowerFactor');
    }

    private function aggCounter(array $a): ?float
    {
        if ($a['CounterID'] <= 0 || !IPS_VariableExists($a['CounterID'])) {
            return null;
        }
        return (float) GetValue($a['CounterID']) * $this->ReadPropertyFloat('ChillerCounterFactor');
    }

    private function evaluateHydraulics(array &$issues, int $now, int $chillersRunning, float $cooling): void
    {
        $vl = $this->read('SupplyTempID');
        $rl = $this->read('ReturnTempID');
        $spread = ($vl !== null && $rl !== null) ? $rl - $vl : 0.0;
        $this->setValueIfChanged('SupplyReturnSpread', round($spread, 2));

        $vl2 = $this->read('SupplyTemp2ID');
        $rl2 = $this->read('ReturnTemp2ID');
        $this->setValueIfChanged('SupplyReturnSpread2', round(($vl2 !== null && $rl2 !== null) ? $rl2 - $vl2 : 0.0, 2));

        $vlMax = $this->ReadPropertyFloat('SupplyTempMax');
        $dTMin = $this->ReadPropertyFloat('DeltaTMin');
        $active = $cooling >= $this->ReadPropertyFloat('MinCoolingActive');
        foreach ([1 => [$vl, $rl], 2 => [$vl2, $rl2]] as $k => [$v, $r]) {
            if ($v !== null && $vlMax > 0 && $v > $vlMax) {
                $this->addIssue($issues, 'vl_high_' . $k, self::L_WARN, sprintf('Vorlauftemperatur Werkzeugkühlung Kreis %d: %s °C > %s °C', $k, $this->fmt($v, 1), $this->fmt($vlMax, 1)));
            }
            if ($v !== null && $r !== null && $dTMin > 0 && $active && ($r - $v) < $dTMin) {
                $this->addIssue($issues, 'low_dt_' . $k, self::L_INFO, sprintf('Geringe Spreizung Kreis %d: %s K (Low-ΔT) – Volumenstrom zu hoch?', $k, $this->fmt($r - $v, 2)));
            }
        }

        $flowMin = $this->ReadPropertyFloat('FlowMin');
        if ($flowMin > 0) {
            foreach (['FlowLeftID' => 'links', 'FlowRightID' => 'rechts'] as $p => $side) {
                $q = $this->read($p);
                if ($q !== null && $q < $flowMin) {
                    $this->addIssue($issues, 'flow_' . $side, self::L_WARN, sprintf('Durchfluss %s %s m³/h < %s m³/h', $side, $this->fmt($q, 1), $this->fmt($flowMin, 1)));
                }
            }
        }

        // Druckregelung
        $dev = 0.0;
        if ($this->ReadPropertyBoolean('MonitorPressure')) {
            $p = $this->read('SupplyPressureID');
            $sp = $this->read('PressureSetpointID');
            if ($p !== null && $sp !== null) {
                $soll = $this->scaleRaw($this->ReadPropertyInteger('PressureSetpointID'), $sp, $this->ReadPropertyFloat('PressureSetpointFactor'));
                $dev = $p - $soll;
                if (abs($dev) > $this->ReadPropertyFloat('PressureTolerance')) {
                    $this->addIssue($issues, 'p_dev', self::L_WARN, sprintf('Druck Werkzeugkühlung %s bar weicht vom Sollwert %s bar ab', $this->fmt($p, 2), $this->fmt($soll, 2)));
                }
            }
        }
        $this->setValueIfChanged('PressureDeviation', round($dev, 2));

        $this->evaluateLoops($issues, $now);
        $this->evaluateActuators($issues, $now);

        // Tank WRG
        $lvl = $this->read('TankLevelID');
        $lMin = $this->ReadPropertyFloat('TankLevelMin');
        $lMax = $this->ReadPropertyFloat('TankLevelMax');
        if ($lvl !== null && $lMin > 0 && $lvl < $lMin) {
            $this->addIssue($issues, 'tank_low', self::L_WARN, sprintf('Füllstand Tank WRG %s cm < %s cm', $this->fmt($lvl, 0), $this->fmt($lMin, 0)));
        }
        if ($lvl !== null && $lMax > 0 && $lvl > $lMax) {
            $this->addIssue($issues, 'tank_high', self::L_WARN, sprintf('Füllstand Tank WRG %s cm > %s cm', $this->fmt($lvl, 0), $this->fmt($lMax, 0)));
        }
        $tt = $this->read('TankTempID');
        $ttMax = $this->ReadPropertyFloat('TankTempMax');
        if ($tt !== null && $ttMax > 0 && $tt > $ttMax) {
            $this->addIssue($issues, 'tank_temp', self::L_WARN, sprintf('Temperatur Tank WRG %s °C > %s °C', $this->fmt($tt, 1), $this->fmt($ttMax, 1)));
        }
    }

    // =====================================================================
    // ISO 50001 – Energieleistungskennzahlen
    // =====================================================================

    private function updateDayVariables(array $day): void
    {
        $this->setValueIfChanged('ElecToday', round((float) ($day['el'] ?? 0.0), 2));
        $this->setValueIfChanged('CoolToday', round((float) ($day['th'] ?? 0.0), 2));
        $this->setValueIfChanged('EERToday', round($this->ratio($day['th'], $day['el']), 2));
        $this->setValueIfChanged('EERGenToday', round($day['ela'] !== null ? $this->ratio($day['th'], $day['ela']) : 0.0, 2));
        $this->setValueIfChanged('OutdoorAvgToday', round((float) ($day['tavg'] ?? 0.0), 1));
        $this->setValueIfChanged('DataCoverageToday', round((float) ($day['cov'] ?? 0.0), 1));
        $this->setValueIfChanged('Power15MaxToday', round((float) ($day['p15'] ?? 0.0), 1));
        $this->setValueIfChanged('FanHoursToday', round((float) ($day['fanh'] ?? 0.0), 2));
    }

    /** Berechnet alle Zeiträume, schreibt die EnPI-Variablen und gibt die Zeiträume für die Kachel zurück. */
    private function updateEnPI(array &$issues, array $today, int $now): array
    {
        $history = $this->loadHistory();
        $all = array_merge($history, [$today]);

        $month = date('Y-m', $now);
        $prevMonth = date('Y-m', strtotime('first day of last month', $now));
        $year = date('Y', $now);
        $prevYear = (string) ((int) $year - 1);
        $yesterday = date('Y-m-d', strtotime('-1 day', strtotime(date('Y-m-d', $now))));
        $from12 = date('Y-m-d', strtotime('-364 days', strtotime(date('Y-m-d', $now))));

        $pfx = static fn (string $p) => static fn (array $r) => strncmp($r['d'], $p, strlen($p)) === 0;
        $periods = [
            'Heute'     => $this->periodSum([$today], static fn () => true),
            'Gestern'   => $this->periodSum($history, static fn (array $r) => $r['d'] === $yesterday),
            'Monat'     => $this->periodSum($all, $pfx($month)),
            'Vormonat'  => $this->periodSum($all, $pfx($prevMonth)),
            'Jahr'      => $this->periodSum($all, $pfx($year)),
            '12 Monate' => $this->periodSum($all, static fn (array $r) => $r['d'] >= $from12),
            'Vorjahr'   => $this->periodSum($all, $pfx($prevYear)),
        ];
        $m = $periods['Monat'];
        $pm = $periods['Vormonat'];
        $y = $periods['Jahr'];
        $py = $periods['Vorjahr'];
        $m12 = $periods['12 Monate'];

        $this->setValueIfChanged('ElecMonth', round($m['el'], 1));
        $this->setValueIfChanged('ElecPrevMonth', round($pm['el'], 1));
        $this->setValueIfChanged('ElecYear', round($y['el'], 1));
        $this->setValueIfChanged('ElecPrevYear', round($py['el'], 1));
        $this->setValueIfChanged('CoolMonth', round($m['th'], 1));
        $this->setValueIfChanged('CoolPrevMonth', round($pm['th'], 1));
        $this->setValueIfChanged('CoolYear', round($y['th'], 1));
        $this->setValueIfChanged('CoolPrevYear', round($py['th'], 1));

        $eerMonth = $m['eerSys'];
        $this->setValueIfChanged('EERMonth', round($eerMonth, 2));
        $this->setValueIfChanged('EERPrevMonth', round($pm['eerSys'], 2));
        $this->setValueIfChanged('EERYear', round($y['eerSys'], 2));
        $this->setValueIfChanged('EERPrevYear', round($py['eerSys'], 2));
        $this->setValueIfChanged('EERSys12M', round($m12['eerSys'], 2));
        $this->setValueIfChanged('EERGenMonth', round($m['eerGen'], 2));
        $this->setValueIfChanged('EERGenYear', round($y['eerGen'], 2));
        $this->setValueIfChanged('EERGen12M', round($m12['eerGen'], 2));
        $this->setValueIfChanged('AuxShareMonth', round($m['aux'], 1));
        $this->setValueIfChanged('AuxShareYear', round($y['aux'], 1));
        $this->setValueIfChanged('SECMonth', round($this->ratio($m['el'], $m['th']) * 1000, 1));
        $this->setValueIfChanged('SECYear', round($this->ratio($y['el'], $y['th']) * 1000, 1));

        $this->setValueIfChanged('FreeCoolShareMonth', round($m['free'], 1));
        $this->setValueIfChanged('FanHoursMonth', round($m['fanh'], 1));
        $this->setValueIfChanged('FanHoursYear', round($y['fanh'], 1));
        $this->setValueIfChanged('FanHoursPerMWhMonth', round($m['fanPerMWh'], 2));
        $this->setValueIfChanged('FreeCoolHoursMonth', round($m['hfree'], 1));
        $this->setValueIfChanged('MixedHoursMonth', round($m['hmix'], 1));
        $this->setValueIfChanged('FreeCoolHoursYear', round($y['hfree'], 1));
        $this->setValueIfChanged('FreeCoolShareYear', round($y['free'], 1));
        $this->setValueIfChanged('CDDMonth', round($m['cdd'], 1));
        $this->setValueIfChanged('CDDYear', round($y['cdd'], 1));

        $co2 = $this->ReadPropertyFloat('CO2Factor') / 1000; // kg/kWh
        $this->setValueIfChanged('CO2Month', round($m['el'] * $co2, 1));
        $this->setValueIfChanged('CO2Year', round($y['el'] * $co2, 1));
        $price = $this->ReadPropertyFloat('EnergyPrice');
        if ($price > 0) {
            $this->setValueIfChanged('CostMonth', round($m['el'] * $price, 2));
            $this->setValueIfChanged('CostYear', round($y['el'] * $price, 2));
        }

        $this->setValueIfChanged('Power15MaxMonth', round($m['p15'], 1));
        $this->setValueIfChanged('Power15MaxYear', round($y['p15'], 1));

        // Baseline / CUSUM (nur abgeschlossene Tage)
        [$a, $b, $c, $active] = $this->baseline();
        $expected = 0.0;
        $actual = 0.0;
        $cusum = 0.0;
        $to = $this->ReadPropertyString('BaselineTo');
        if ($active) {
            foreach ($history as $r) {
                if ($r['el'] === null || $r['th'] === null) {
                    continue;
                }
                $exp = $a + $b * $r['th'] + $c * (float) ($r['cdd'] ?? 0.0);
                if (substr($r['d'], 0, 7) === $month) {
                    $expected += $exp;
                    $actual += $r['el'];
                }
                if ($this->isDate($to) && $r['d'] > $to) {
                    $cusum += $r['el'] - $exp;
                }
            }
        }
        $this->setValueIfChanged('BaselineExpectedMonth', round($expected, 1));
        $this->setValueIfChanged('BaselineDeviationMonth', round($expected > 0 ? ($actual - $expected) / $expected * 100 : 0.0, 1));
        $this->setValueIfChanged('CUSUM', round($cusum, 1));

        $target = $this->ReadPropertyFloat('EERTarget');
        if ($target > 0 && $m['el'] > 100 && $eerMonth < $target) {
            $this->addIssue($issues, 'enpi_target', self::L_INFO, sprintf('EnPI-Ziel verfehlt: System-EER Monat %s < Ziel %s', $this->fmt($eerMonth, 2), $this->fmt($target, 2)));
        }
        return $periods;
    }

    /**
     * Summiert Tagesdatensätze. el = Strom gesamt, ela = Kältemaschinen, eln = Pumpen + Steuerung.
     * EER Erzeugung und Pumpenanteil nur über Tage, an denen der Kältemaschinenstrom bekannt ist.
     */
    private function periodSum(array $records, callable $match): array
    {
        $s = ['el' => 0.0, 'eln' => 0.0, 'ela' => 0.0, 'elk' => 0.0, 'elnk' => 0.0, 'thk' => 0.0, 'th' => 0.0,
            'fc' => 0.0, 'thfc' => 0.0, 'cdd' => 0.0, 'p15' => 0.0, 'days' => 0, 'fanh' => 0.0, 'thfan' => 0.0, 'hfree' => 0.0, 'hmix' => 0.0];
        foreach ($records as $r) {
            if (!$match($r)) {
                continue;
            }
            $s['days']++;
            $s['el'] += (float) ($r['el'] ?? 0.0);
            $s['eln'] += (float) ($r['eln'] ?? $r['el'] ?? 0.0);
            $s['th'] += (float) ($r['th'] ?? 0.0);
            if (($r['ela'] ?? null) !== null) {
                $s['ela'] += (float) $r['ela'];
                $s['elk'] += (float) ($r['el'] ?? 0.0);
                $s['elnk'] += (float) ($r['eln'] ?? 0.0);
                $s['thk'] += (float) ($r['th'] ?? 0.0);
            }
            if (($r['fc'] ?? null) !== null) {
                $s['fc'] += (float) $r['fc'];
                $s['thfc'] += (float) ($r['th'] ?? 0.0);
            }
            $s['cdd'] += (float) ($r['cdd'] ?? 0.0);
            $s['p15'] = max($s['p15'], (float) ($r['p15'] ?? 0.0));
            if (($r['fanh'] ?? null) !== null) {
                $s['fanh'] += (float) $r['fanh'];
                $s['thfan'] += (float) ($r['th'] ?? 0.0);
            }
            if (is_array($r['mh'] ?? null)) {
                $s['hfree'] += (float) ($r['mh'][1] ?? 0.0);
                $s['hmix'] += (float) ($r['mh'][2] ?? 0.0);
            }
        }
        $s['eerSys'] = $this->ratio($s['th'], $s['el']);
        $s['eerGen'] = $this->ratio($s['thk'], $s['ela']);
        $s['aux'] = $s['elk'] > 0.5 ? $s['elnk'] / $s['elk'] * 100 : 0.0;
        $s['free'] = $this->ratio($s['fc'], $s['thfc']) * 100;
        $s['fanPerMWh'] = $s['thfan'] > 0.5 ? $s['fanh'] / ($s['thfan'] / 1000) : 0.0;
        return $s;
    }

    private function baseline(): array
    {
        $a = $this->ReadPropertyFloat('BaselineA');
        $b = $this->ReadPropertyFloat('BaselineB');
        $c = $this->ReadPropertyFloat('BaselineC');
        return [$a, $b, $c, ($a != 0.0 || $b != 0.0 || $c != 0.0)];
    }

    /** Kleinste Quadrate für y = a + b·th (+ c·cdd). Gibt [a, b, c] oder null zurück. */
    private function ols(array $rows, array $y, bool $withCdd): ?array
    {
        $n = $withCdd ? 3 : 2;
        $xtx = array_fill(0, $n, array_fill(0, $n, 0.0));
        $xty = array_fill(0, $n, 0.0);
        foreach ($rows as $k => $r) {
            $x = [1.0, (float) $r['th']];
            if ($withCdd) {
                $x[] = (float) ($r['cdd'] ?? 0.0);
            }
            for ($i = 0; $i < $n; $i++) {
                $xty[$i] += $x[$i] * $y[$k];
                for ($j = 0; $j < $n; $j++) {
                    $xtx[$i][$j] += $x[$i] * $x[$j];
                }
            }
        }
        $sol = $this->solve($xtx, $xty);
        if ($sol === null) {
            return null;
        }
        return [$sol[0], $sol[1], $withCdd ? $sol[2] : 0.0];
    }

    /** Gauß-Elimination mit Spaltenpivotisierung. */
    private function solve(array $m, array $v): ?array
    {
        $n = count($v);
        for ($col = 0; $col < $n; $col++) {
            $pivot = $col;
            for ($row = $col + 1; $row < $n; $row++) {
                if (abs($m[$row][$col]) > abs($m[$pivot][$col])) {
                    $pivot = $row;
                }
            }
            $scale = max(1.0, abs($m[$col][$col]), abs($m[$pivot][$col]));
            if (abs($m[$pivot][$col]) < 1e-9 * $scale) {
                return null;
            }
            [$m[$col], $m[$pivot]] = [$m[$pivot], $m[$col]];
            [$v[$col], $v[$pivot]] = [$v[$pivot], $v[$col]];
            for ($row = $col + 1; $row < $n; $row++) {
                $f = $m[$row][$col] / $m[$col][$col];
                for ($k = $col; $k < $n; $k++) {
                    $m[$row][$k] -= $f * $m[$col][$k];
                }
                $v[$row] -= $f * $v[$col];
            }
        }
        $x = array_fill(0, $n, 0.0);
        for ($row = $n - 1; $row >= 0; $row--) {
            $sum = $v[$row];
            for ($k = $row + 1; $k < $n; $k++) {
                $sum -= $m[$row][$k] * $x[$k];
            }
            $x[$row] = $sum / $m[$row][$row];
        }
        foreach ($x as $val) {
            if (!is_finite($val)) {
                return null;
            }
        }
        return $x;
    }

    // =====================================================================
    // Tageszustand / Historie
    // =====================================================================

    private function newToday(string $date, ?float $counter, ?float $failures): array
    {
        return [
            'd' => $date, 'e0' => $counter, 'f0' => $failures, 'eli' => 0.0, 'th' => 0.0, 'fc' => 0.0,
            'tw' => 0.0, 'tdt' => 0, 'cov' => 0, 'dts' => 0, 'p15' => 0.0, 'run' => [], 'mh' => [0.0, 0.0, 0.0, 0.0],
            'ai' => [], 'ac0' => [],
        ];
    }

    private function loadToday(int $now, ?float $counter, ?float $failures): array
    {
        $date = date('Y-m-d', $now);
        $t = json_decode($this->ReadAttributeString('Today'), true);
        if (!is_array($t) || !isset($t['d'])) {
            $t = $this->newToday($date, $counter, $failures);
        } elseif ($t['d'] !== $date) {
            // Tageswechsel: Vortag abschließen
            $gap = (strtotime($date) - strtotime($t['d'])) > 86400 + 3600;
            $rec = $this->dayRecord($t, $counter, $now, $gap);
            $history = $this->loadHistory();
            $history = array_values(array_filter($history, static fn ($r) => $r['d'] !== $rec['d']));
            $history[] = $rec;
            $this->storeHistory($history);

            $this->setValueIfChanged('ElecYesterday', round((float) ($rec['el'] ?? 0.0), 2));
            $this->setValueIfChanged('CoolYesterday', round((float) ($rec['th'] ?? 0.0), 2));
            $this->setValueIfChanged('EERYesterday', round($this->ratio($rec['th'], $rec['el']), 2));
            $this->setValueIfChanged('EERGenYesterday', round($rec['ela'] !== null ? $this->ratio($rec['th'], $rec['ela']) : 0.0, 2));
            foreach ($this->getAggregates() as $i => $a) {
                if ($this->hasIdent("A{$i}_StartsToday")) {
                    $this->setValueIfChanged("A{$i}_StartsToday", 0);
                    $this->setValueIfChanged("A{$i}_HoursToday", 0.0);
                }
            }
            $t = $this->newToday($date, $counter, $failures);
        }
        if ($t['e0'] === null && $counter !== null) {
            $t['e0'] = $counter;
        }
        if ($t['f0'] === null && $failures !== null) {
            $t['f0'] = $failures;
        }
        // Zählerstände der Kältemaschinen zu Tagesbeginn
        foreach ($this->getAggregates() as $i => $a) {
            if (!isset($t['ac0'][$i]) || $t['ac0'][$i] === null) {
                $t['ac0'][$i] = $this->aggCounter($a);
            }
        }
        return $t;
    }

    /** Erstellt den Tagesdatensatz (laufend oder abgeschlossen). */
    private function dayRecord(array $t, ?float $counter, int $now, bool $gap): array
    {
        // Pumpen + Steuerung (EMU): Zählerdifferenz, sonst integrierte Leistung
        $eln = $t['eli'];
        if (!$gap && $counter !== null && $t['e0'] !== null && $counter >= $t['e0']) {
            $eln = $counter - $t['e0'];
        }
        // Kältemaschinen: je Maschine Zählerdifferenz, sonst integrierte Leistung
        $ela = null;
        foreach ($this->getAggregates() as $i => $a) {
            if ($a['Type'] !== self::TYPE_CHILLER || ($a['PowerID'] <= 0 && $a['CounterID'] <= 0)) {
                continue;
            }
            $c = $this->aggCounter($a);
            $c0 = $t['ac0'][$i] ?? null;
            if (!$gap && $c !== null && $c0 !== null && $c >= $c0) {
                $ela = ($ela ?? 0.0) + ($c - $c0);
            } else {
                $ela = ($ela ?? 0.0) + (float) ($t['ai'][$i] ?? 0.0);
            }
        }
        $el = $eln + ($ela ?? 0.0);
        $tavg = $t['tdt'] > 0 ? $t['tw'] / $t['tdt'] : null;
        // Datenabdeckung: laufender Tag bezogen auf die bisher vergangene Zeit, abgeschlossener Tag auf 24 h
        $span = $t['d'] === date('Y-m-d', $now) ? $now - strtotime($t['d']) : 86400;
        $runChillers = 0.0;
        $runFans = 0.0;
        $starts = 0;
        foreach ($this->getAggregates() as $i => $a) {
            if ($a['Type'] === self::TYPE_FAN) {
                $runFans += (float) ($t['run'][$i] ?? 0.0);
            }
            if ($a['Type'] === self::TYPE_CHILLER) {
                $runChillers += (float) ($t['run'][$i] ?? 0.0);
                $starts += $this->hasIdent("A{$i}_StartsToday") ? (int) $this->GetValue("A{$i}_StartsToday") : 0;
            }
        }
        return [
            'd'      => $t['d'],
            'el'     => round((float) $el, 2),
            'eln'    => round((float) $eln, 2),
            'ela'    => $ela !== null ? round($ela, 2) : null,
            'th'     => round((float) $t['th'], 2),
            'fc'     => round((float) $t['fc'], 2),
            'tavg'   => $tavg !== null ? round($tavg, 2) : null,
            'cdd'    => $tavg !== null ? round(max(0.0, $tavg - $this->ReadPropertyFloat('CDDBase')), 2) : null,
            'p15'    => round((float) $t['p15'], 1),
            'cov'    => round(min(100.0, $t['cov'] / max(1, $span) * 100), 1),
            'run'    => round($runChillers, 2),
            'fanh'   => round($runFans, 2),
            'starts' => $starts,
            'mh'     => array_map(static fn ($h) => round((float) $h, 2), array_values($t['mh'])),
            'src'    => 'live',
        ];
    }

    private function loadHistory(): array
    {
        return $this->cached('history', function () {
            $h = json_decode($this->ReadAttributeString('History'), true);
            return is_array($h) ? $h : [];
        });
    }

    private function storeHistory(array $history): void
    {
        usort($history, static fn ($a, $b) => strcmp($a['d'], $b['d']));
        if (count($history) > self::HISTORY_DAYS) {
            $history = array_slice($history, -self::HISTORY_DAYS);
        }
        $this->WriteAttributeString('History', json_encode(array_values($history)));
        unset($this->cache['history']);
    }

    private function archiveDaily(int $aid, int $vid, int $start, int $end, bool $counter): array
    {
        if ($vid <= 0 || !IPS_VariableExists($vid) || !AC_GetLoggingStatus($aid, $vid)) {
            return [];
        }
        $isCounter = AC_GetAggregationType($aid, $vid) === 1;
        $rows = AC_GetAggregatedValues($aid, $vid, 1, $start, $end - 1, 0);
        $out = [];
        foreach ($rows as $r) {
            $d = date('Y-m-d', (int) $r['TimeStamp']);
            if ($counter) {
                $out[$d] = $isCounter ? (float) $r['Avg'] : (float) $r['Max'] - (float) $r['Min'];
            } else {
                $out[$d] = (float) $r['Avg'];
            }
        }
        return $out;
    }

    // =====================================================================
    // Aggregate
    // =====================================================================

    /** Statuswort 0=Aus, 1=Ein, 2=Störung, 4=Sperre (bitweise). Bool true -> Ein. */
    private function decodeStatus($raw): array
    {
        $v = is_bool($raw) ? (int) $raw : (int) round((float) $raw);
        return [($v & 1) === 1, ($v & 2) === 2, ($v & 4) === 4, $v];
    }

    private function processAggState(int $index, bool $running): void
    {
        if (!isset($this->cache['aggStates'])) {
            $this->cache['aggStates'] = json_decode($this->ReadAttributeString('AggStates'), true) ?: [];
        }
        $key = (string) $index;
        $prev = $this->cache['aggStates'][$key] ?? null;
        if ($prev === false && $running) {
            if ($this->hasIdent("A{$index}_StartsTotal")) {
                $this->setValueIfChanged("A{$index}_StartsTotal", (int) $this->GetValue("A{$index}_StartsTotal") + 1);
                $this->setValueIfChanged("A{$index}_StartsToday", (int) $this->GetValue("A{$index}_StartsToday") + 1);
            }
            $log = json_decode($this->ReadAttributeString('StartLog'), true) ?: [];
            $log[$key][] = time();
            $this->WriteAttributeString('StartLog', json_encode($log));
        }
        if ($prev !== $running) {
            $this->cache['aggStates'][$key] = $running;
            $this->WriteAttributeString('AggStates', json_encode($this->cache['aggStates']));
        }
    }

    /** Pro PHP-Aufruf zwischengespeicherte Listen und Werte (Systemlast). */
    private array $cache = [];
    private array $valueCache = [];

    private function resetCache(): void
    {
        $this->cache = [];
        $this->valueCache = [];
    }

    private function cached(string $key, callable $fn)
    {
        if (!array_key_exists($key, $this->cache)) {
            $this->cache[$key] = $fn();
        }
        return $this->cache[$key];
    }

    /** Variable nur schreiben, wenn sich der Wert ändert (spart Ereignisse, Visualisierungs-Updates und Archiv-Schreibvorgänge). */
    private function setValueIfChanged(string $ident, $value): void
    {
        if (!array_key_exists($ident, $this->valueCache)) {
            $this->valueCache[$ident] = @$this->GetValue($ident);
        }
        if ($this->valueCache[$ident] === $value) {
            return;
        }
        $this->SetValue($ident, $value);
        $this->valueCache[$ident] = $value;
    }

    /** Attribut nur schreiben, wenn sich der Inhalt ändert. */
    private function writeAttrIfChanged(string $name, string $value): void
    {
        if ($this->ReadAttributeString($name) !== $value) {
            $this->WriteAttributeString($name, $value);
        }
    }

    private function getAggregates(): array
    {
        return $this->cached('aggregates', fn () => $this->loadAggregates());
    }

    private function loadAggregates(): array
    {
        $list = json_decode($this->ReadPropertyString('Aggregates'), true);
        $out = [];
        foreach (is_array($list) ? $list : [] as $a) {
            $out[] = [
                'Name'       => trim((string) ($a['Name'] ?? '')) ?: 'Aggregat ' . (count($out) + 1),
                'Label'      => trim((string) ($a['Label'] ?? '')),
                'Type'       => (int) ($a['Type'] ?? self::TYPE_OTHER),
                'VariableID' => (int) ($a['VariableID'] ?? 0),
                'PowerID'    => (int) ($a['PowerID'] ?? 0),
                'CounterID'  => (int) ($a['CounterID'] ?? 0),
                'HoursID'    => (int) ($a['HoursID'] ?? 0),
                'SetpointID' => (int) ($a['SetpointID'] ?? 0),
            ];
            if (count($out) >= self::MAX_AGGREGATES) {
                break;
            }
        }
        return $out;
    }

    /** Kennung plus Anzeigename, z. B. „PCD54 (Trane 1)“ – für Meldungen und Variablennamen. */
    private function aggTitle(array $a): string
    {
        return $a['Name'] . ($a['Label'] !== '' ? ' (' . $a['Label'] . ')' : '');
    }

    /** Anzeigename gekürzt für knappe Grafikflächen. */
    private function shortLabel(string $label, int $max): string
    {
        return mb_strlen($label) > $max ? rtrim(mb_substr($label, 0, $max - 1)) . '…' : $label;
    }

    private function getAlarms(): array
    {
        return $this->cached('getAlarms', fn () => $this->getAlarmsLoad());
    }

    private function getAlarmsLoad(): array
    {
        $list = json_decode($this->ReadPropertyString('Alarms'), true);
        $out = [];
        foreach (is_array($list) ? $list : [] as $a) {
            $out[] = [
                'Name'          => trim((string) ($a['Name'] ?? '')) ?: 'Störmeldung ' . (count($out) + 1),
                'VariableID'    => (int) ($a['VariableID'] ?? 0),
                'ActiveOnFalse' => (bool) ($a['ActiveOnFalse'] ?? false),
            ];
        }
        return $out;
    }

    private function getLoops(): array
    {
        return $this->cached('getLoops', fn () => $this->getLoopsLoad());
    }

    private function getLoopsLoad(): array
    {
        $list = json_decode($this->ReadPropertyString('Loops'), true);
        $out = [];
        foreach (is_array($list) ? $list : [] as $l) {
            $level = (int) ($l['Level'] ?? self::L_INFO);
            $out[] = [
                'Name'       => trim((string) ($l['Name'] ?? '')) ?: 'Regelkreis ' . (count($out) + 1),
                'ActualID'   => (int) ($l['ActualID'] ?? 0),
                'SetpointID' => (int) ($l['SetpointID'] ?? 0),
                'Factor'     => (float) ($l['Factor'] ?? 1.0),
                'Tolerance'  => (float) ($l['Tolerance'] ?? 0.0),
                'Minutes'    => max(0, (int) ($l['Minutes'] ?? 30)),
                'Level'      => in_array($level, [self::L_INFO, self::L_WARN, self::L_FAULT], true) ? $level : self::L_INFO,
            ];
        }
        return array_slice($out, 0, 20);
    }

    private function getActuators(): array
    {
        return $this->cached('getActuators', fn () => $this->getActuatorsLoad());
    }

    private function getActuatorsLoad(): array
    {
        $list = json_decode($this->ReadPropertyString('Actuators'), true);
        $out = [];
        foreach (is_array($list) ? $list : [] as $a) {
            $level = (int) ($a['Level'] ?? self::L_INFO);
            $out[] = [
                'Name'       => trim((string) ($a['Name'] ?? '')) ?: 'Stellglied ' . (count($out) + 1),
                'VariableID' => (int) ($a['VariableID'] ?? 0),
                'Factor'     => (float) ($a['Factor'] ?? 1.0),
                'Threshold'  => (float) ($a['Threshold'] ?? 0.0),
                'Minutes'    => max(0, (int) ($a['Minutes'] ?? 60)),
                'Level'      => in_array($level, [self::L_INFO, self::L_WARN, self::L_FAULT], true) ? $level : self::L_INFO,
            ];
        }
        return array_slice($out, 0, 20);
    }

    private function getLimits(): array
    {
        return $this->cached('getLimits', fn () => $this->getLimitsLoad());
    }

    private function getLimitsLoad(): array
    {
        $list = json_decode($this->ReadPropertyString('Limits'), true);
        $out = [];
        foreach (is_array($list) ? $list : [] as $l) {
            $level = (int) ($l['Level'] ?? self::L_WARN);
            $out[] = [
                'Name'       => trim((string) ($l['Name'] ?? '')) ?: 'Messwert ' . (count($out) + 1),
                'VariableID' => (int) ($l['VariableID'] ?? 0),
                'Min'        => (float) ($l['Min'] ?? 0),
                'Max'        => (float) ($l['Max'] ?? 0),
                'Level'      => in_array($level, [self::L_INFO, self::L_WARN, self::L_FAULT], true) ? $level : self::L_WARN,
            ];
        }
        return $out;
    }

    // =====================================================================
    // Meldungen / Benachrichtigung
    // =====================================================================

    private function addIssue(array &$issues, string $key, int $level, string $text): void
    {
        $issues[$key] = [$level, $text];
    }

    /** Warnungen/Hinweise erst nach Ablauf der Verzögerung aktiv, Störungen sofort. */
    private function debounce(array $issues, int $now): array
    {
        $delay = max(0, $this->ReadPropertyInteger('WarningDelay'));
        $pending = json_decode($this->ReadAttributeString('Pending'), true) ?: [];
        $confirmed = [];
        $newPending = [];
        foreach ($issues as $key => $issue) {
            $since = $pending[$key] ?? $now;
            $newPending[$key] = $since;
            if ($issue[0] === self::L_FAULT || $now - $since >= $delay) {
                $confirmed[$key] = $issue;
            }
        }
        $this->writeAttrIfChanged('Pending', json_encode($newPending));
        return $confirmed;
    }

    private function handleNotifications(array $confirmed, int $level): void
    {
        $previous = json_decode($this->ReadAttributeString('ActiveKeys'), true) ?: [];
        $current = [];
        foreach ($confirmed as $key => $issue) {
            if ($issue[0] < self::L_WARN) {
                continue;
            }
            $current[] = $key;
            if (!in_array($key, $previous, true)) {
                $this->LogMessage($issue[1], $issue[0] === self::L_FAULT ? KL_ERROR : KL_WARNING);
                $this->notify('Kälteanlage: ' . self::LEVEL_TEXT[$issue[0]], $issue[1]);
            }
        }
        if (count($previous) > 0 && count($current) === 0) {
            $this->LogMessage('Kälteanlage: alle Warnungen/Störungen gegangen', KL_NOTIFY);
            $this->notify('Kälteanlage', 'Alle Warnungen/Störungen sind gegangen.');
        }
        $this->writeAttrIfChanged('ActiveKeys', json_encode($current));
    }

    private function notify(string $title, string $text): void
    {
        $type = $this->ReadPropertyInteger('NotificationType');
        $target = $this->ReadPropertyInteger('NotificationInstanceID');
        if ($type === 0 || $target <= 0 || !IPS_InstanceExists($target)) {
            return;
        }
        $title = mb_substr($title, 0, 32);
        $text = mb_substr($text, 0, 256);
        try {
            if ($type === 1 && function_exists('VISU_PostNotification')) {
                @VISU_PostNotification($target, $title, $text, 'Warning', $this->InstanceID);
            } elseif ($type === 2 && function_exists('WFC_PushNotification')) {
                @WFC_PushNotification($target, $title, $text, 'alarm', $this->InstanceID);
            }
        } catch (Throwable $e) {
            $this->SendDebug('Benachrichtigung', $e->getMessage(), 0);
        }
    }

    // =====================================================================
    // Kachel-Visualisierung (HTML)
    // =====================================================================

    /**
     * Kachel „Kältezentrale“ im Design des Maschinenmonitors (responsiv per Container-Queries):
     *   breit (≥ 760 px): Kennzahlen links, Tabellen rechts · mittel: untereinander · schmal (< 420 px): kompakt
     */
    private function buildTile(array $d): string
    {
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $num = fn (?float $v, int $dg = 2) => $this->fmt($v ?? 0.0, $dg);
        $eerText = fn (float $v) => $v > 0 ? $this->fmt($v, 2) : '–';
        $gGen = [$this->ReadPropertyFloat('GenThresholdOk'), $this->ReadPropertyFloat('GenThresholdCheck')];
        $gSys = [$this->ReadPropertyFloat('SysThresholdOk'), $this->ReadPropertyFloat('SysThresholdCheck')];
        $ampel = static function (float $v, array $g): string {
            if ($v <= 0) {
                return 'off';
            }
            if ($v >= $g[0]) {
                return 'ok';
            }
            return $v >= $g[1] ? 'pruefen' : 'krit';
        };
        $ampelText = ['ok' => 'OK', 'pruefen' => 'Prüfen', 'krit' => 'Kritisch', 'off' => 'Aus'];
        $genKnown = $d['pGen'] !== null;
        $ico = self::DETAIL_ICON;

        // ---------- Kennzahlen ----------
        $kpis = '';
        $tiles = [
            ['EER Erzeugung' . self::info('eer_gen'), 'Kälte / Strom Kälteanlagen', $d['eerGen'], $this->GetValue('EERGen15'), $gGen, $genKnown],
            ['System-EER' . self::info('eer_sys'), ($d['eerSysWhy'] ?? '') !== '' ? 'kein Wert: ' . $d['eerSysWhy'] : 'inkl. Pumpen + Steuerung', $d['eerSys'], $this->GetValue('EERSys15'), $gSys, true],
        ];
        foreach ($tiles as [$titel, $hinweis, $live, $gl, $g, $known]) {
            $a = $known ? $ampel((float) $live, $g) : 'off';
            $kpis .= "<div class='tile' data-d='eer'><div class='th'><span class='lbl'>$titel$ico</span><span class='pill p-$a'>" . ($known ? $ampelText[$a] : 'Kein Zähler') . '</span></div>'
                . "<div class='big c-$a'>" . ($known ? $eerText((float) $live) : '–') . '</div>'
                . "<div class='sub'>Ø 15 min <b>" . ($known ? $eerText((float) $gl) : '–') . "</b> · $hinweis</div></div>";
        }

        // ---------- Status Anlagen ----------
        $laufen = 0;
        $status = '';
        $chillers = array_values(array_filter($d['aggs'], static fn ($x) => $x['type'] === self::TYPE_CHILLER));
        foreach ($chillers as $ag) {
            $st = $ag['state'];
            $an = $st === 'on';
            if ($an) {
                $laufen++;
            }
            $dot = ['on' => 'd-an', 'off' => 'd-aus', 'fault' => 'd-krit', 'locked' => 'd-pruefen', 'unknown' => 'd-aus'][$st];
            $val = match ($st) {
                'on'      => $ag['p'] !== null ? $num($ag['p'], 1) . ' kW' : 'Ein',
                'fault'   => 'Störung',
                'locked'  => 'Sperre',
                'unknown' => '?',
                default   => 'Aus',
            };
            $status .= "<div class='st" . ($an || $st === 'fault' ? '' : ' aus') . "' data-d='agg:" . $ag['idx'] . "'><span class='dot $dot'></span>"
                . "<span class='nm'>" . $e($ag['name']) . (($ag['label'] ?? '') !== '' ? " <span class='lbv'>" . $e($ag['label']) . '</span>' : '') . ($ag['sp'] !== null ? " <span class='spv'>SW " . $num($ag['sp'], 1) . ' °C</span>' : '') . '</span>'
                . "<span class='vl" . ($st === 'fault' ? ' c-krit' : '') . "'>$val</span></div>";
        }
        $status .= "<div class='st' data-d='emu'><span class='dot d-info'></span><span class='nm'>Pumpen + Steuerung</span>"
            . "<span class='vl'>" . $num($d['pAux'], 1) . ' kW</span></div>';

        // ---------- Kälteleistung / Lastverteilung ----------
        $nL = $e($this->ReadPropertyString('RingLeftName'));
        $nR = $e($this->ReadPropertyString('RingRightName'));
        $k1 = max(0.0, (float) ($d['qLeft'] ?? 0.0));
        $k2 = max(0.0, (float) ($d['qRight'] ?? 0.0));
        $kSum = ($d['qLeft'] !== null || $d['qRight'] !== null) ? $k1 + $k2 : $d['cooling'];
        $anteil = ($k1 + $k2) > 0 ? (int) round($k1 / ($k1 + $k2) * 100) : 50;
        $pGen = (float) ($d['pGen'] ?? 0.0);
        $pAux = (float) ($d['pAux'] ?? 0.0);
        $kaelte = "<div class='tile' data-d='cooling'><div class='th'><span class='lbl'>Kälteleistung aktuell" . self::info('cooling') . "$ico</span><span class='kzv'>" . $num($kSum, 1) . ' kW</span></div>'
            . "<div class='bar'><div class='l' style='width:{$anteil}%'></div></div>"
            . "<div class='kzf'><span>$nL: " . $num($k1, 1) . " kW ($anteil %)</span><span>$nR: " . $num($k2, 1) . ' kW (' . (100 - $anteil) . ' %)</span></div>'
            . "<div class='sub'>Strom gesamt " . $num($pGen + $pAux, 1) . ' kW · Kälteanlagen ' . ($genKnown ? $num($pGen, 1) . ' kW' : '–')
            . ' · ' . self::MODE_TEXT[$d['mode']] . '</div></div>';

        // ---------- Meldungen ----------
        $meld = '';
        if (count($d['issues'])) {
            $cls = [self::L_INFO => 'd-info', self::L_WARN => 'd-pruefen', self::L_FAULT => 'd-krit'];
            $meld = "<div class='card'><h2 data-d='messages'>Meldungen" . self::info('messages') . "$ico</h2><div class='ml'>";
            foreach ($d['issues'] as $issue) {
                $meld .= "<div class='mi'><span class='dot " . ($cls[$issue[0]] ?? 'd-info') . "'></span><span><b>" . self::LEVEL_TEXT[$issue[0]] . ':</b> ' . $e($issue[1]) . '</span></div>';
            }
            $meld .= '</div></div>';
        }

        // ---------- Tabelle Energiekennzahlen ----------
        $zeilen = '';
        foreach (['Heute', 'Gestern', 'Monat', 'Vormonat', 'Jahr', '12 Monate'] as $label) {
            $ps = $d['periods'][$label];
            $eg = $genKnown || $ps['ela'] > 0 ? $ps['eerGen'] : 0.0;
            $es = $ps['eerSys'];
            $n = $ps['aux'];
            $rk = ['Heute' => '24h', 'Gestern' => '7d', 'Monat' => '30d', 'Vormonat' => '30d', 'Jahr' => '12m', '12 Monate' => '12m'][$label];
            $zeilen .= '<tr' . ($label === 'Heute' ? " class='cur'" : '') . " data-d='eer@$rk'><td>$label</td>"
                . "<td class='c-" . $ampel($eg, $gGen) . " b'>" . $eerText($eg) . '</td>'
                . "<td class='c-" . $ampel($es, $gSys) . " b'>" . $eerText($es) . '</td>'
                . "<td class='opt'>" . ($n > 0 ? $num($n, 1) . ' %' : '–') . '</td></tr>';
        }

        // ---------- Tabelle ISO 50001 ----------
        $iso = '';
        foreach (['Monat', 'Vormonat', 'Jahr', '12 Monate'] as $label) {
            $ps = $d['periods'][$label];
            $sec = $ps['th'] > 0 ? $ps['el'] / $ps['th'] * 1000 : 0.0;
            $iso .= "<tr data-d='iso@" . (in_array($label, ['Monat', 'Vormonat'], true) ? '30d' : '12m') . "'><td>$label</td><td>" . $num($ps['el'] / 1000, 1) . '</td><td>' . $num($ps['th'] / 1000, 1) . '</td>'
                . '<td>' . ($sec > 0 ? $num($sec, 0) : '–') . "</td><td class='opt'>" . ($ps['thfc'] > 0 ? $num($ps['free'], 1) . ' %' : '–') . '</td></tr>';
        }
        $m = $d['periods']['Monat'];
        [, , , $blActive] = $this->baseline();
        $isoSub = '15-min-Spitze Monat <b>' . $num($m['p15'], 1) . ' kW</b>';
        if ($blActive) {
            $dev = (float) $this->GetValue('BaselineDeviationMonth');
            $isoSub .= " · Baseline <b class='c-" . ($dev <= 0 ? 'ok' : 'pruefen') . "'>" . ($dev > 0 ? '+' : '') . $num($dev, 1) . ' %</b>'
                . ' · CUSUM <b>' . $num($this->GetValue('CUSUM') / 1000, 1) . ' MWh</b>';
        }
        $isoSub .= ' · CO₂ Monat <b>' . $num($m['el'] * $this->ReadPropertyFloat('CO2Factor') / 1e6, 1) . ' t</b>';
        if ($m['fanh'] > 0) {
            $isoSub .= ' · Lüfter <b>' . $num($m['fanPerMWh'], 2) . ' h/MWh</b>';
        }

        // ---------- Pumpen & Freikühler ----------
        $dotCls = ['on' => 'd-an', 'off' => 'd-aus', 'fault' => 'd-krit', 'locked' => 'd-pruefen', 'unknown' => 'd-aus'];
        $short = static function (string $n): string {
            if (preg_match('/\bP\d{3}\b/', $n, $m)) {
                return $m[0];
            }
            if (preg_match('/(P[A-Z]{2}\d{2})[-_][A-Z]{2}00(\d)/', $n, $m)) {
                return $m[1] . '.' . $m[2];
            }
            return $n;
        };
        $pumps = array_values(array_filter($d['aggs'], static fn ($x) => $x['type'] === self::TYPE_PUMP));
        $fans = array_values(array_filter($d['aggs'], static fn ($x) => $x['type'] === self::TYPE_FAN));
        $others = array_values(array_filter($d['aggs'], static fn ($x) => $x['type'] === self::TYPE_OTHER));
        $aux = '';
        if (count($pumps) || count($fans)) {
            $aux = "<div class='card'><h2 data-d='emu'>Pumpen &amp; Freikühler" . self::info('aux') . "$ico</h2><div class='ax'>";
            if (count($pumps)) {
                $on = count(array_filter($pumps, static fn ($x) => $x['state'] === 'on'));
                $flt = count(array_filter($pumps, static fn ($x) => $x['state'] === 'fault'));
                $aux .= "<div class='axh'><span>Pumpen</span><span><b>$on</b> von " . count($pumps) . ' in Betrieb'
                    . ($flt ? " · <b class='c-krit'>$flt Störung</b>" : '') . '</span></div><div class="chips">';
                foreach ($pumps as $pp) {
                    $aux .= "<span data-d='agg:" . $pp['idx'] . "' class='chip" . ($pp['state'] === 'on' ? '' : ' aus') . "' title='" . $e($pp['name']) . "'><span class='dot " . $dotCls[$pp['state']] . "'></span>" . $e($short($pp['name'])) . '</span>';
                }
                $aux .= '</div>';
            }
            // Freikühler je Gruppe (PCD21, PCD22 …), Sollwert/Rücklauf aus den Regelkreisen
            $groups = [];
            foreach ($fans as $f) {
                $g = preg_match('/(PCD\d{2})/', $f['name'], $m) ? $m[1] : 'Freikühler';
                $groups[$g][] = $f;
            }
            $loopVals = [];
            foreach ($this->getLoops() as $i => $l) {
                if ($this->hasIdent("LOOP{$i}_Setpoint")) {
                    $loopVals[] = ['name' => $l['Name'], 'act' => $this->readID($l['ActualID']), 'sp' => (float) $this->GetValue("LOOP{$i}_Setpoint")];
                }
            }
            foreach ($groups as $g => $list) {
                $on = count(array_filter($list, static fn ($x) => $x['state'] === 'on'));
                $info = '';
                foreach ($loopVals as $lv) {
                    if (strpos($lv['name'], $g) !== false && $lv['act'] !== null) {
                        $info = ' · RL ' . $num($lv['act'], 1) . ' / SW ' . $num($lv['sp'], 1) . ' °C';
                    }
                }
                $aux .= "<div class='axh' data-d='freecool'><span>Freikühler $g$ico</span><span><b>$on</b> von " . count($list) . " Lüfter$info</span></div><div class='fans'>";
                foreach ($list as $f) {
                    $aux .= "<span data-d='agg:" . $f['idx'] . "' class='dot " . $dotCls[$f['state']] . "' title='" . $e($f['name']) . "'></span>";
                }
                $aux .= '</div>';
            }
            if (count($others)) {
                $on = count(array_filter($others, static fn ($x) => $x['state'] === 'on'));
                $lk = count(array_filter($others, static fn ($x) => $x['state'] === 'locked'));
                $aux .= "<div class='axh'><span>Weitere Aggregate</span><span><b>$on</b> von " . count($others) . ' in Betrieb' . ($lk ? " · $lk gesperrt" : '') . '</span></div>';
            }
            $aux .= "<div class='sub'>Lüfterlaufzeit heute <b>" . $num($this->GetValue('FanHoursToday'), 1) . ' h</b> · Freikühlbetrieb Monat <b>'
                . $num($d['periods']['Monat']['hfree'], 0) . ' h</b> · Mischbetrieb <b>' . $num($d['periods']['Monat']['hmix'], 0) . ' h</b></div>';
            $aux .= '</div></div>';
        }

        // ---------- Regelkreise ----------
        $reg = '';
        $loopRows = '';
        foreach ($this->getLoops() as $i => $l) {
            if (!$this->hasIdent("LOOP{$i}_Setpoint")) {
                continue;
            }
            $act = $this->readID($l['ActualID']);
            $dev = (float) $this->GetValue("LOOP{$i}_Deviation");
            $cls = ($l['Tolerance'] > 0 && abs($dev) > $l['Tolerance']) ? 'pruefen' : 'ok';
            $loopRows .= "<tr data-d='loop:$i'><td>" . $e($l['Name']) . '</td><td>' . ($act !== null ? $num($act, 1) : '–') . '</td><td>' . $num($this->GetValue("LOOP{$i}_Setpoint"), 1)
                . "</td><td class='c-$cls b'>" . ($dev > 0 ? '+' : '') . $num($dev, 1) . ' K</td></tr>';
        }
        $actRows = '';
        foreach ($this->getActuators() as $i => $a) {
            if (!$this->hasIdent("ACT{$i}_Value")) {
                continue;
            }
            $v = (float) $this->GetValue("ACT{$i}_Value");
            $cls = ($a['Threshold'] > 0 && $v >= $a['Threshold']) ? 'pruefen' : 'ok';
            $actRows .= "<div class='ac' data-d='act:$i'><span class='nm'>" . $e($a['Name']) . "</span><span class='abar'><span class='af a-$cls' style='width:" . max(0, min(100, (int) round($v))) . "%'></span></span><span class='vl'>" . $num($v, 0) . ' %</span></div>';
        }
        if ($loopRows !== '' || $actRows !== '') {
            $reg = "<div class='card'><h2>Regelkreise" . self::info('loops') . '</h2>';   // Zeilen öffnen die Details
            if ($loopRows !== '') {
                $reg .= "<div class='tw'><table class='rk'><tr><th>Regelkreis</th><th>Ist °C</th><th>Soll °C</th><th>Abw.</th></tr>$loopRows</table></div>";
            }
            if ($actRows !== '') {
                $reg .= "<div class='acs'>$actRows</div>";
            }
            $reg .= '</div>';
        }

        // ---------- Kopf ----------
        $title = $e($this->ReadPropertyString('TileTitle'));
        $anzahl = count($chillers);
        $iOv = self::info('overview');
        $swOv = self::viewSwitch('ov');
        $iChill = self::info('chillers');
        $iEnpi = self::info('enpi');
        $iIso = self::info('iso');
        $pillAnl = $laufen > 0 ? 'p-ok' : 'p-off';
        $pillSt = [self::L_OK => 'p-ok', self::L_INFO => 'p-info', self::L_WARN => 'p-pruefen', self::L_FAULT => 'p-krit'][$d['level']];
        $stTxt = self::LEVEL_TEXT[$d['level']];
        $stand = date('d.m.Y H:i', $d['now']);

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
     padding:clamp(10px,3cqi,20px);font-family:'Poppins',"Segoe UI",Roboto,-apple-system,sans-serif;font-size:13px;overflow:auto}
  .hd{display:flex;flex-wrap:wrap;align-items:center;gap:6px 12px;margin-bottom:14px}
  .hd h1{font-size:clamp(16px,4cqi,22px);font-weight:700;letter-spacing:-.2px;flex:1 1 auto}
  .hd .stand{color:var(--mut);font-size:12px}
  .pill{display:inline-block;border-radius:999px;padding:3px 10px;font-size:11.5px;font-weight:600;white-space:nowrap}
  .pill::before{content:"● ";font-size:9px;vertical-align:1px}
  .p-ok{background:#e3f5e8;color:#15803d}
  .p-pruefen{background:#fdf1c7;color:#9a5b00}
  .p-krit{background:#fde4e4;color:#c0262c}
  .p-off{background:#eceff3;color:#6b7385}
  .p-info{background:#e3ecfd;color:#2456b8}

  .grid{display:grid;gap:12px;grid-template-columns:1fr}
  .col{display:flex;flex-direction:column;gap:12px;min-width:0}
  .kpis{display:grid;gap:12px;grid-template-columns:repeat(2,minmax(0,1fr))}

  .tile{background:var(--tile);border-radius:12px;padding:14px 16px;min-width:0}
  .th{display:flex;justify-content:space-between;align-items:center;gap:8px}
  .lbl{color:var(--mut);font-size:12.5px}
  .big{font-size:clamp(30px,9cqi,46px);font-weight:700;line-height:1.15;margin:4px 0 2px;letter-spacing:-.5px}
  .sub{color:var(--mut);font-size:11.5px;margin-top:4px}
  .sub b{color:var(--txt)}
  .kzv{font-size:clamp(18px,5cqi,24px);font-weight:700}

  .vsw{display:none;gap:3px;background:#eef1f6;border-radius:999px;padding:3px}
  .vsw button{border:0;background:transparent;color:var(--mut);font:600 11.5px 'Poppins',sans-serif;border-radius:999px;padding:3px 11px;cursor:pointer}
  .vsw button.on{background:#ffffff;color:#2456b8;box-shadow:0 1px 3px rgba(30,42,59,.12)}
  .dbtn,.hb,.ibtn,.hint{display:none}
  .ibtn{width:17px;height:17px;border-radius:50%;background:#eef1f6;color:var(--mut);font:italic 700 11px/17px Georgia,serif;text-align:center;margin-left:6px;vertical-align:1px;flex:none;align-items:center;justify-content:center}
  .hint{color:var(--mut);font-size:11px;align-items:center;gap:2px;margin-top:-4px}
  .dbtn{width:17px;height:17px;border-radius:5px;background:#e3ecfd;align-items:center;justify-content:center;margin-left:6px;vertical-align:-3px;flex:none}
  .dbtn svg{width:11px;height:11px;fill:none;stroke:var(--info);stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
  .hb{border-radius:999px;padding:3px 10px;font-size:11.5px;font-weight:600;background:#e3ecfd;color:#2456b8;white-space:nowrap}
  .c-ok{color:var(--ok)} .c-pruefen{color:var(--pruefen)} .c-krit{color:var(--krit)} .c-off{color:var(--off)}
  .sub b.c-ok{color:var(--ok)} .sub b.c-pruefen{color:var(--pruefen)}

  .sts{display:grid;gap:8px;grid-template-columns:repeat(2,minmax(0,1fr))}
  .st{display:flex;align-items:center;gap:8px;background:var(--tile);border-radius:10px;padding:9px 12px;min-width:0}
  .st .nm{flex:1;min-width:0;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .st .vl{font-weight:700;white-space:nowrap}
  .st.aus{color:var(--mut)}
  .dot{width:9px;height:9px;border-radius:50%;flex:none}
  .d-an{background:var(--ok);box-shadow:0 0 0 3px #16a34a26}
  .d-aus{background:var(--off)}
  .d-info{background:var(--info)}
  .d-pruefen{background:var(--pruefen)}
  .d-krit{background:var(--krit);box-shadow:0 0 0 3px #e5484d26}

  /* Skala Kälteleistung – unverändert */
  .bar{height:8px;border-radius:4px;background:#8a6dff;overflow:hidden;margin-top:10px}
  .bar .l{height:100%;background:#4c8dff}
  .kzf{display:flex;justify-content:space-between;flex-wrap:wrap;gap:4px;color:var(--mut);font-size:11px;margin-top:5px}

  .card{border:1px solid var(--line);border-radius:12px;overflow:hidden;min-width:0}
  .card h2{font-size:14px;font-weight:700;padding:12px 14px}
  .card .sub{padding:0 14px 12px}
  .tw{overflow-x:auto}
  table{width:100%;border-collapse:collapse;font:inherit;color:inherit}
  th{background:var(--head);color:var(--txt);font-weight:600;font-size:12px;text-align:right;padding:8px 12px;white-space:nowrap}
  td{text-align:right;padding:9px 12px;border-bottom:1px solid var(--line);font-variant-numeric:tabular-nums;white-space:nowrap}
  th:first-child,td:first-child{text-align:left}
  tr:last-child td{border-bottom:none}
  tr.cur td{background:#f5f8fc;font-weight:600}
  td.b{font-weight:700}
  .ml{padding:0 14px 12px;display:flex;flex-direction:column;gap:6px}
  .mi{display:flex;align-items:baseline;gap:8px;font-size:12.5px}
  .mi .dot{position:relative;top:1px}
  .spv{color:var(--mut);font-size:11px;font-weight:500;margin-left:4px}
  .lbv{color:var(--info);font-size:11.5px;font-weight:600;margin-left:4px}
  .ax{padding:0 14px 12px;display:flex;flex-direction:column;gap:8px}
  .ax .sub{margin-top:2px;padding:0}
  .axh{display:flex;justify-content:space-between;gap:8px;font-size:12.5px;flex-wrap:wrap}
  .axh span:first-child{color:var(--mut)}
  .chips{display:flex;flex-wrap:wrap;gap:6px}
  .chip{display:inline-flex;align-items:center;gap:6px;background:var(--tile);border-radius:8px;padding:4px 9px;font-size:12px;font-weight:600}
  .chip.aus{color:var(--mut);font-weight:500}
  .fans{display:flex;flex-wrap:wrap;gap:6px;padding:2px 0}
  .fans .dot{width:12px;height:12px}
  .acs{padding:10px 14px 12px;display:flex;flex-direction:column;gap:7px;border-top:1px solid var(--line)}
  .ac{display:grid;grid-template-columns:minmax(0,1fr) 90px 48px;align-items:center;gap:10px;font-size:12.5px}
  .ac .nm{white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .ac .vl{text-align:right;font-weight:700;font-variant-numeric:tabular-nums}
  .abar{height:6px;border-radius:3px;background:var(--head);overflow:hidden}
  .af{display:block;height:100%}
  .a-ok{background:var(--info)} .a-pruefen{background:var(--pruefen)}

  /* breit: zwei Spalten */
  @container (min-width:760px){
    .grid{grid-template-columns:minmax(0,1.1fr) minmax(0,1fr)}
  }
  /* zwei Spalten, aber schmal (≈ 760–1200 px): Tabellen kompakter, damit nichts abgeschnitten wird */
  @container (min-width:760px) and (max-width:1200px){
    th{font-size:10.5px;padding:6px 6px;white-space:normal}
    td{font-size:11.5px;padding:7px 6px}
    td:first-child{white-space:normal}
  }
  /* Smartphone (iPhone ≈ 390 px): alles kleiner, zwei Spalten bleiben erhalten */
  @container (max-width:520px){
    .w{font-size:11.5px;padding:10px;border-radius:12px}
    .hd{margin-bottom:8px;gap:4px 8px}
    .hd h1{font-size:15px}
    .hd .stand{width:100%;order:3;font-size:10.5px}
    .pill{font-size:10px;padding:2px 7px}
    .grid,.col,.kpis{gap:8px}
    .tile{padding:9px 10px;border-radius:10px}
    .lbl{font-size:10.5px}
    .big{font-size:26px;margin:2px 0 0}
    .sub{font-size:10px;margin-top:2px}
    .kzv{font-size:15px}
    .bar{height:6px;margin-top:6px}
    .kzf{font-size:9.5px}
    .sts{gap:6px}
    .st{padding:6px 8px;gap:6px;border-radius:8px;font-size:11px}
    .spv{font-size:9.5px;margin-left:2px}
    .lbv{font-size:10px;margin-left:2px}
    .dot{width:7px;height:7px}
    .card{border-radius:10px}
    .card h2{font-size:12px;padding:8px 10px}
    .card .sub{padding:0 10px 8px}
    th{font-size:10px;padding:5px 6px}
    td{font-size:11px;padding:5px 6px}
    .opt{display:none}
    .rk td:first-child{white-space:normal}
    .ax{padding:0 10px 8px;gap:6px}
    .ax .sub{padding:0}
    .axh{font-size:10.5px}
    .chips{gap:4px}
    .chip{font-size:10px;padding:2px 6px;gap:4px;border-radius:6px}
    .fans{gap:4px}
    .fans .dot{width:9px;height:9px}
    .ml{padding:0 10px 8px;gap:4px}
    .mi{font-size:10.5px;gap:6px}
    .acs{padding:6px 10px 8px;gap:5px}
    .ac{grid-template-columns:minmax(0,1fr) 50px 38px;font-size:10.5px;gap:6px}
  }
  /* sehr schmal: Kennzahlen untereinander */
  @container (max-width:330px){
    .kpis,.sts{grid-template-columns:minmax(0,1fr)}
  }
</style>
<div class="w">
  <div class="hd">
    <h1>$title$iOv</h1>
    $swOv
    <span class="pill $pillSt">$stTxt</span>
    <span class="pill $pillAnl">$laufen von $anzahl in Betrieb</span>
    <span class="hb" data-d="messages">Meldungsverlauf</span>
    <span class="stand">Stand $stand</span>
  </div>
  <div class="grid">
    <div class="col">
      <div class="kpis">$kpis</div>
      <div class="sts">$status</div>
      <div class="hint">Kältemaschinen und Pumpen + Steuerung antippen für Verlauf und Details $iChill <span class="hb" data-v="km" style="margin-left:6px">Alle Kältemaschinen</span></div>
      $kaelte
      $aux
      $meld
    </div>
    <div class="col">
      <div class="card">
        <h2 data-d="eer">Energiekennzahlen$iEnpi$ico</h2>
        <div class="tw">
          <table>
            <tr><th>Zeitraum</th><th>EER Erzeugung</th><th>System-EER</th><th class="opt">Anteil Pumpen</th></tr>
            $zeilen
          </table>
        </div>
      </div>
      <div class="card">
        <h2 data-d="iso">ISO 50001 – Energieleistung$iIso$ico</h2>
        <div class="tw">
          <table>
            <tr><th>Zeitraum</th><th>Strom MWh</th><th>Kälte MWh</th><th>kWh/MWh</th><th class="opt">Freikühlung</th></tr>
            $iso
          </table>
        </div>
        <div class="sub" style="margin-top:8px">$isoSub</div>
      </div>
      $reg
    </div>
  </div>
</div>
HTML;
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

    /**
     * Kachel „Kältezentrale Schema“: vereinfachtes Anlagenschema nach Funktion (warm, kalt, Freikühlung, Verbraucher, WRG)
     * mit Live-Werten. Lüfter drehen und Leitungen fließen, wenn die zugehörigen Aggregate laufen.
     * Zuordnung der Pumpen über das Kennzeichen: PCC1x Kondensation, PCC2x Freikühler, PCC3x Werkzeugkühlung,
     * PCC5x Kältemaschinen, PCC7x Wärmerückgewinnung.
     */
    private function buildSchema(array $d): string
    {
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $n = fn ($v, int $dg = 1) => $v === null ? '–' : $this->fmt((float) $v, $dg);
        $aggs = $d['aggs'];
        $byName = static fn (string $re) => array_values(array_filter($aggs, static fn ($a) => (bool) preg_match($re, $a['name'])));
        $pumps = static fn (int $g) => array_values(array_filter($aggs, static fn ($a) => $a['type'] === self::TYPE_PUMP && preg_match('/PCC' . $g . '\d/', $a['name'])));
        $anyOn = static fn (array $l) => count(array_filter($l, static fn ($a) => $a['state'] === 'on')) > 0;
        $cntOn = static fn (array $l) => count(array_filter($l, static fn ($a) => $a['state'] === 'on'));
        $loop = function (string $needle): ?array {
            foreach ($this->getLoops() as $i => $l) {
                if (stripos($l['Name'], $needle) !== false && $this->hasIdent("LOOP{$i}_Setpoint")) {
                    return ['act' => $this->readID($l['ActualID']), 'sp' => (float) $this->GetValue("LOOP{$i}_Setpoint")];
                }
            }
            return null;
        };
        $actuator = function (string $needle): ?float {
            foreach ($this->getActuators() as $i => $a) {
                if (stripos($a['Name'], $needle) !== false && $this->hasIdent("ACT{$i}_Value")) {
                    return (float) $this->GetValue("ACT{$i}_Value");
                }
            }
            return null;
        };
        $limit = function (string $needle): ?array {
            foreach ($this->getLimits() as $l) {
                if (stripos($l['Name'], $needle) !== false) {
                    return ['v' => $this->readID($l['VariableID']), 'min' => $l['Min'], 'max' => $l['Max']];
                }
            }
            return null;
        };
        $st = ['on' => 'on', 'off' => 'off', 'fault' => 'flt', 'locked' => 'lck', 'unknown' => 'off'];
        // Detail-Schlüssel (HTML-SDK): Klick auf ein Bauteil öffnet Diagramme/Details
        $hit = static fn (string $key, string $inner) => $key === '' ? $inner : "<g class='hit' data-d='$key'>$inner</g>";
        $loopIdx = function (string $needle): string {
            foreach ($this->getLoops() as $i => $l) {
                if (stripos($l['Name'], $needle) !== false && $this->hasIdent("LOOP{$i}_Setpoint")) {
                    return "loop:$i";
                }
            }
            return '';
        };
        $actIdx = function (string $needle): string {
            foreach ($this->getActuators() as $i => $a) {
                if (stripos($a['Name'], $needle) !== false && $this->hasIdent("ACT{$i}_Value")) {
                    return "act:$i";
                }
            }
            return '';
        };
        $aggKey = static fn (array $a) => isset($a['idx']) ? 'agg:' . $a['idx'] : '';

        // ---------- SVG-Bausteine ----------
        $fan = static function (float $x, float $y, float $r, string $state, string $title, string $key = '') use ($e, $st): string {
            $b = '';
            foreach ([0, 120, 240] as $a) {
                $b .= sprintf("<ellipse cx='0' cy='%.1F' rx='%.1F' ry='%.1F' transform='rotate(%d)'/>", -$r * 0.4, $r * 0.24, $r * 0.42, $a);
            }
            return sprintf("<g class='fan f-%s' transform='translate(%.1F,%.1F)'%s><title>%s</title><circle class='fb' r='%.1F'/><g class='bl'><circle r='%.1F' fill='none' stroke='none'/>%s</g><circle class='hub' r='%.1F'/></g>",
                $st[$state] ?? 'off', $x, $y, $key !== '' ? " data-d='$key'" : '', $e($title), $r, $r - 2, $b, $r * 0.16);
        };
        $pump = static function (float $x, float $y, array $a, string $label) use ($e, $st, $hit, $aggKey): string {
            return $hit($aggKey($a), sprintf("<g class='pmp f-%s' transform='translate(%.1F,%.1F)'><title>%s</title><circle r='12'/><path d='M-5,-7 L8,0 L-5,7 Z'/></g><text class='t-xs mut' x='%.1F' y='%.1F' text-anchor='middle'>%s</text>",
                $st[$a['state']] ?? 'off', $x, $y, $e($a['name']), $x, $y + 27, $e($label)));
        };
        $pipe = static fn (string $path, string $kind, bool $active) => "<path class='pipe k-$kind" . ($active ? ' flow' : '') . "' d='$path'/>";
        $badge = static function (float $x, float $y, string $text, string $cls = '') use ($e): string {
            $w = mb_strlen($text) * 6.4 + 16;
            return sprintf("<g class='bdg %s'><rect x='%.1F' y='%.1F' width='%.1F' height='20' rx='10'/><text x='%.1F' y='%.1F' text-anchor='middle'>%s</text></g>",
                $cls, $x - $w / 2, $y - 14, $w, $x, $y, $e($text));
        };
        $tank = function (float $x, float $y, float $w, float $h, ?float $level, float $min, float $max, string $title, string $big, string $sub) use ($e, $n): string {
            $scale = $max > 0 ? $max + 5 : 200.0;
            $pct = $level !== null ? max(0.0, min(1.0, $level / $scale)) : 0.0;
            $cls = ($level !== null && (($min > 0 && $level < $min) || ($max > 0 && $level > $max))) ? 'lv-warn' : 'lv-ok';
            $o = sprintf("<rect class='tank' x='%.1F' y='%.1F' width='%.1F' height='%.1F' rx='12'/>", $x, $y, $w, $h);
            if ($level !== null) {
                $fh = ($h - 6) * $pct;
                $o .= sprintf("<rect class='lv %s' x='%.1F' y='%.1F' width='%.1F' height='%.1F' rx='9'/>", $cls, $x + 3, $y + $h - 3 - $fh, $w - 6, $fh);
                foreach ([[$min, 'min'], [$max, 'max']] as [$v, $lbl]) {
                    if ($v > 0) {
                        $my = $y + $h - 3 - ($h - 6) * min(1.0, $v / $scale);
                        $o .= sprintf("<line class='mk' x1='%.1F' x2='%.1F' y1='%.1F' y2='%.1F'/>", $x + 3, $x + $w - 3, $my, $my);
                    }
                }
            }
            $o .= sprintf("<text class='t-xs mut' x='%.1F' y='%.1F' text-anchor='middle'>%s</text>", $x + $w / 2, $y + 18, $e($title));
            $o .= sprintf("<text class='t-lg' x='%.1F' y='%.1F' text-anchor='middle'>%s</text>", $x + $w / 2, $y + $h / 2 + 12, $e($big));
            $o .= sprintf("<text class='t-xs mut' x='%.1F' y='%.1F' text-anchor='middle'>%s</text>", $x + $w / 2, $y + $h / 2 + 28, $e($sub));
            return $o;
        };
        $iSvg = static fn (float $x, float $y, string $key) => sprintf("<g class='ibtn' data-i='%s' transform='translate(%.1F,%.1F)'><circle r='8'/><text y='4' text-anchor='middle'>i</text></g>", $key, $x, $y);
        $zone = static fn (float $x, float $y, float $w, float $h, string $t, string $key = '', string $info = '') => sprintf("<rect class='zone' x='%.1F' y='%.1F' width='%.1F' height='%.1F' rx='14'%s/><text class='t-sm zt' x='%.1F' y='%.1F'%s>%s</text>",
            $x, $y, $w, $h, $key !== '' ? " data-d='$key'" : '', $x + 14, $y + 22, $key !== '' ? " data-d='$key'" : '', htmlspecialchars($t, ENT_QUOTES))
            . ($info !== '' ? $iSvg($x + $w - 18, $y + 18, $info) : '');

        $svgBack = '';   // Leitungen (hinten)
        $svg = '';       // Bauteile (vorne)

        // ---------- Zonen ----------
        $svgBack .= $zone(10, 10, 220, 530, 'Kältemaschinen', '', 'z_chillers');
        $svgBack .= $zone(250, 10, 940, 180, 'Freikühler & Dachlüfter · außen', 'freecool', 'z_free');
        $svgBack .= $zone(250, 225, 320, 315, 'Kondensation / Freikühlung', $loopIdx('Kondensation'), 'z_kond');
        $svgBack .= $zone(590, 225, 350, 315, 'Werkzeugkühlung', 'pressure', 'z_wk');
        $svgBack .= $zone(960, 225, 230, 315, 'Wärmerückgewinnung', 'tanks', 'z_wrg');
        $svgBack .= $zone(250, 560, 940, 230, 'Verbraucher Werkzeugkühlung', 'cooling', 'z_cons');
        $svgBack .= $zone(10, 560, 220, 230, 'Legende', '', 'z_legend');
        $svgBack .= "<line class='frost' x1='250' x2='1190' y1='205' y2='205'/>";
        $svg .= "<text class='t-xs frostt' x='1186' y='219' text-anchor='end'>Frostgrenze · außen " . $n($this->read('OutdoorTempID')) . ' °C</text>';

        // ---------- Freikühler ----------
        $fanGroups = [];
        foreach ($byName('/Freikühler-Lüfter|Lüfter/i') as $f) {
            if ($f['type'] === self::TYPE_FAN && preg_match('/(PCD\d{2})/', $f['name'], $m)) {
                $fanGroups[$m[1]][] = $f;
            }
        }
        ksort($fanGroups);
        $fanGroups = array_reverse($fanGroups, true); // wie im Anlagenbild: PCD22 links, PCD21 rechts
        $fkX = [270, 590];
        $fkPipeX = [];
        $gi = 0;
        $fkActive = false;
        foreach ($fanGroups as $g => $list) {
            if ($gi > 1) {
                break;
            }
            $x0 = $fkX[$gi];
            $lp = $loop($g);
            $on = $cntOn($list);
            $fkActive = $fkActive || $on > 0;
            $svg .= $hit('freecool', sprintf("<text class='t-md' x='%d' y='52'>Freikühler %s</text><text class='t-xs mut' x='%d' y='52' text-anchor='end'>%d/%d Lüfter%s</text>",
                $x0, $e($g), $x0 + 290, $on, count($list), $lp ? ' · RL ' . $n($lp['act']) . ' / SW ' . $n($lp['sp']) . ' °C' : ''));
            foreach (array_values($list) as $k => $f) {
                $svg .= $fan($x0 + 22 + ($k % 6) * 49, 80 + intdiv($k, 6) * 42, 17, $f['state'], $f['name'], $aggKey($f));
            }
            $svg .= sprintf("<rect class='coil' x='%d' y='150' width='290' height='12' rx='6'/>", $x0);
            $fkPipeX[$g] = [$x0 + 145, $anyOn($list)];
            $gi++;
        }
        $roof = $byName('/Dachventilator/');
        if (count($roof)) {
            $svg .= sprintf("<text class='t-md' x='925' y='52'>Dachlüfter</text><text class='t-xs mut' x='1176' y='52' text-anchor='end'>%d/%d</text>", $cntOn($roof), count($roof));
            foreach ($roof as $k => $f) {
                $svg .= $fan(950 + $k * 64, 105, 22, $f['state'], $f['name'], $aggKey($f));
            }
        }

        // ---------- Kondensation ----------
        $heat = $byName('/Heizung/');
        $roof = $roof ?? [];
        if (count($heat)) {
            $svg .= "<text class='t-xs mut' x='" . (300 + count($heat) * 36) . "' y='276'>Defizitbeheizung</text>";
            foreach ($heat as $k => $h) {
                $svg .= sprintf("<g class='htr f-%s' transform='translate(%d,272)' data-d='" . $aggKey($h) . "'><title>%s</title><rect x='-14' y='-10' width='28' height='20' rx='6'/><path d='M-8,0 l4,-5 l4,5 l4,-5 l4,5'/></g>",
                    $st[$h['state']] ?? 'off', 286 + $k * 36, $e($h['name']));
            }
        }
        $kond = $loop('Kondensation');
        $svg .= $hit($loopIdx('Kondensation'), $tank(290, 300, 250, 100, null, 0, 0, 'Tank Kondensation PCD12', $kond ? $n($kond['act']) . ' °C' : '–', $kond ? 'Soll ' . $n($kond['sp']) . ' °C' : ''));
        foreach ([['PCR12', 300], ['PCR13', 425]] as [$mx, $x]) {
            $v = $actuator($mx);
            if ($v !== null) {
                $svg .= "<g class='hit' data-d='" . $actIdx($mx) . "'>" . sprintf("<text class='t-xs mut' x='%d' y='424'>Mischer %s</text><rect class='mb' x='%d' y='432' width='80' height='6' rx='3'/><rect class='mf%s' x='%d' y='432' width='%.1F' height='6' rx='3'/><text class='t-xs b' x='%d' y='439' text-anchor='end'>%s %%</text>",
                    $x, $mx, $x, $v >= 99 ? ' warn' : '', $x, 80 * max(0, min(100, $v)) / 100, $x + 118, $n($v, 0)) . '</g>';
            }
        }
        $kPumps = array_merge($pumps(1), $pumps(2));
        foreach ($kPumps as $k => $pp) {
            $svg .= $pump(295 + $k * 55, 482, $pp, preg_match('/\b(P\d{3})\b/', $pp['name'], $m) ? $m[1] : 'Pumpe');
        }

        // Leitungen Freikühler -> Kondensation (Freikühlung)
        $tx = [[505, 213], [530, 221]];
        $gi = 0;
        foreach ($fkPipeX as $g => [$px, $on]) {
            [$ex, $ey] = $tx[$gi] ?? $tx[0];
            $svgBack .= $pipe("M$px,162 L$px,$ey L$ex,$ey L$ex,300", 'free', $on);
            $gi++;
        }

        // ---------- Kältemaschinen ----------
        $chillers = array_values(array_filter($aggs, static fn ($a) => $a['type'] === self::TYPE_CHILLER));
        $count = max(1, count($chillers));
        $ch = min(150, (int) floor((490 - 10 * ($count - 1)) / $count));
        $anyChiller = false;
        $firstY = null;
        $lastY = 0;
        foreach ($chillers as $k => $c) {
            $y = 42 + $k * ($ch + 10);
            $on = $c['state'] === 'on';
            $anyChiller = $anyChiller || $on;
            $cls = $st[$c['state']] ?? 'off';
            $stTxt = ['on' => 'in Betrieb', 'off' => 'aus', 'fault' => 'Störung', 'locked' => 'gesperrt', 'unknown' => '–'][$c['state']];
            $lbl = ($c['label'] ?? '') !== '' ? $this->shortLabel($c['label'], 16) : '';
            $pTxt = $c['p'] !== null ? $n($c['p']) . ' kW' : ($on ? 'Ein' : 'Aus');
            $spTxt = $c['sp'] !== null ? 'SW ' . $n($c['sp']) . ' °C' : '';
            $svg .= "<g class='hit' data-d='" . $aggKey($c) . "'>" . sprintf("<rect class='card' x='22' y='%d' width='196' height='%d' rx='12'/>", $y, $ch);
            if ($ch >= 100) {
                // normale Karte: Kennung, Name · Status, Leistung groß, Sollwert
                $svg .= sprintf("<g class='km f-%s' transform='translate(52,%d)'><circle r='18'/><path d='M0,-10 V10 M-9,-5 L9,5 M-9,5 L9,-5'/></g>", $cls, $y + 32);
                $svg .= sprintf("<text class='t-md' x='80' y='%d'>%s</text>", $y + 24, $e($c['name']));
                if ($lbl !== '') {
                    $svg .= sprintf("<text class='t-xs lbl' x='80' y='%d'>%s</text>", $y + 38, $e($lbl));
                }
                $svg .= sprintf("<text class='t-xs mut' x='80' y='%d'>%s</text>", $y + ($lbl !== '' ? 51 : 42), $stTxt);
                $svg .= sprintf("<text class='t-lg' x='34' y='%d'>%s</text><text class='t-xs mut' x='206' y='%d' text-anchor='end'>%s</text>", $y + 84, $pTxt, $y + 84, $spTxt);
            } else {
                // kompakte Karte (mehr als 4 Kältemaschinen)
                $cy = $y + (int) ($ch / 2);
                $svg .= sprintf("<g class='km f-%s' transform='translate(44,%d)'><circle r='13'/><path d='M0,-7 V7 M-6,-3.5 L6,3.5 M-6,3.5 L6,-3.5'/></g>", $cls, $cy);
                if ($ch >= 70) {
                    // drei Zeilen: Kennung + Leistung / Name / Status · Sollwert
                    $svg .= sprintf("<text class='t-md' x='66' y='%d'>%s</text><text class='t-md' x='206' y='%d' text-anchor='end'>%s</text>", $cy - 10, $e($c['name']), $cy - 10, $pTxt);
                    if ($lbl !== '') {
                        $svg .= sprintf("<text class='t-xs lbl' x='66' y='%d'>%s</text>", $cy + 5, $e($this->shortLabel($c['label'], 20)));
                    }
                    $svg .= sprintf("<text class='t-xs mut' x='66' y='%d'>%s</text>", $cy + ($lbl !== '' ? 19 : 8), $e($stTxt . ($spTxt !== '' ? ' · ' . $spTxt : '')));
                } else {
                    // zwei Zeilen: Kennung + Leistung / Name · Status
                    $svg .= sprintf("<text class='t-md' x='66' y='%d'>%s</text><text class='t-md' x='206' y='%d' text-anchor='end'>%s</text>", $cy - 3, $e($c['name']), $cy - 3, $pTxt);
                    $svg .= sprintf("<text class='t-xs mut' x='66' y='%d'>%s</text>", $cy + 12, $e(($lbl !== '' ? $this->shortLabel($c['label'], 12) . ' · ' : '') . $stTxt));
                }
            }
            $svg .= '</g>';
            if (preg_match('/PCD(\d{2})/', $c['name'], $m)) {
                foreach ($byName('/PCC' . $m[1] . '/') as $pp) {
                    if ($ch >= 120) {
                        $svg .= $pump(48, $y + $ch - 28, $pp, '');
                        $svg .= sprintf("<text class='t-xs mut' x='68' y='%d'>Pumpe %s</text>", $y + $ch - 24, $e(preg_match('/\b(P\d{3})\b/', $pp['name'], $mm) ? $mm[1] : 'PCC' . $m[1]));
                    }
                }
            }
            // Stichleitungen zu den Sammlern: warm (Kondensator) und kalt (Verdampfer)
            $svgBack .= $pipe(sprintf('M218,%d L242,%d', $y + 40, $y + 40), 'warm', $on);
            $svgBack .= $pipe(sprintf('M218,%d L232,%d', $y + $ch - 30, $y + $ch - 30), 'cold', $on);
            $firstY = $firstY ?? $y;
            $lastY = $y + $ch;
        }
        if (count($chillers)) {
            // Sammler warm -> Tank Kondensation, Sammler kalt -> Tank Werkzeugkühlung
            $svgBack .= $pipe(sprintf('M242,%d L242,350 L290,350', $firstY + 40), 'warm', $anyChiller);
            $svgBack .= $pipe(sprintf('M232,%d L232,552 L600,552 L600,320 L615,320', $firstY + $ch - 30), 'cold', $anyChiller);
        }

        // ---------- Werkzeugkühlung: Tanks -> Saugsammler -> Pumpen mit FU -> Drucksammler -> Kreise ----------
        foreach ([['PCD31', 615], ['PCD51', 785]] as [$t, $x]) {
            $l = $limit($t);
            $lv = $l['v'] ?? null;
            $svg .= $hit('tanks', $tank($x, 258, 140, 112, $lv, (float) ($l['min'] ?? 0), (float) ($l['max'] ?? 0), 'Tank ' . $t, $lv !== null ? $n($lv, 0) . ' cm' : '–', ''));
        }
        $wkPumps = array_slice($pumps(3), 0, 3);
        $wkOn = $anyOn($wkPumps);
        $fu = $actuator('Druckregler');   // gemeinsamer Stellwert der Umrichter
        $svgBack .= $pipe('M755,345 L785,345', 'cold', $wkOn);                                    // Verbindung der Tanks
        $svgBack .= $pipe('M685,370 L685,395', 'cold', $wkOn) . $pipe('M855,370 L855,395', 'cold', $wkOn);
        $svgBack .= $pipe('M640,395 L900,395', 'cold', $wkOn);                                    // Saugsammler
        $svgBack .= $pipe('M640,500 L905,500', 'cons', $wkOn);                                    // Drucksammler
        $svg .= "<text class='t-xs mut' x='636' y='389' text-anchor='end'>Saug</text><text class='t-xs mut' x='636' y='494' text-anchor='end'>Druck</text>";
        foreach ($wkPumps as $k => $pp) {
            $bx = 670 + $k * 100;
            $on = $pp['state'] === 'on';
            $svgBack .= $pipe("M$bx,395 L$bx,500", $on ? 'cons' : 'cold', $on);
            $svg .= $pump($bx, 421, $pp, '');
            $pct = ($on && $fu !== null) ? max(0.0, min(100.0, $fu)) : null;
            $svg .= sprintf("<g class='fu f-%s' data-d='pressure'><title>%s · Frequenzumrichter</title><rect class='fbx' x='%d' y='446' width='76' height='28' rx='8'/>"
                . "<text class='t-xs' x='%d' y='461'>FU %d</text><text class='t-xs b' x='%d' y='461' text-anchor='end'>%s</text>"
                . "<rect class='fub' x='%d' y='466' width='64' height='3' rx='1.5'/><rect class='fuf' x='%d' y='466' width='%.1F' height='3' rx='1.5'/></g>",
                $st[$pp['state']] ?? 'off', $e($pp['name']), $bx - 38, $bx - 31, $k + 1, $bx + 31, $pct !== null ? $n($pct, 1) . ' %' : ($pp['state'] === 'fault' ? 'Stör.' : 'aus'),
                $bx - 32, $bx - 32, 64 * ($pct ?? 0) / 100);
        }
        // Manometer am Drucksammler
        $svg .= "<g class='gauge' data-d='pressure' transform='translate(918,500)'><circle r='11'/><path d='M0,0 L6,-6'/></g>";
        $psp = $this->read('PressureSetpointID');
        $svg .= "<g class='hit' data-d='pressure'>" . $badge(872, 530, $n($this->read('SupplyPressureID'), 2) . ' bar' . ($psp !== null ? ' · SW ' . $n($this->scaleRaw($this->ReadPropertyInteger('PressureSetpointID'), $psp, $this->ReadPropertyFloat('PressureSetpointFactor')), 2) : '')) . '</g>';

        // ---------- Wärmerückgewinnung ----------
        $wrgLevel = $this->read('TankLevelID');
        $svg .= "<g class='hit' data-d='tanks'>" . $tank(980, 262, 190, 76, $wrgLevel, $this->ReadPropertyFloat('TankLevelMin'), $this->ReadPropertyFloat('TankLevelMax'),
            'Tank WRG PCD21', $wrgLevel !== null ? $n($wrgLevel, 0) . ' cm' : '–', $n($this->read('TankTempID')) . ' °C') . '</g>';
        $lh = $byName('/Luftheizgerät/');
        if (count($lh)) {
            $svg .= sprintf("<text class='t-xs mut' x='975' y='362'>Luftheizgeräte %d/%d</text>", $cntOn($lh), count($lh));
            foreach ($lh as $k => $f) {
                $svg .= $fan(1000 + ($k % 3) * 46, 385 + intdiv($k, 3) * 40, 15, $f['state'], $f['name'], $aggKey($f));
            }
        }
        $wrgPumps = $pumps(7);
        foreach ($wrgPumps as $k => $pp) {
            $svg .= $pump(1135, 372 + $k * 52, $pp, preg_match('/\b(P\d{3})\b/', $pp['name'], $m) ? $m[1] : '');
        }
        $svgBack .= $pipe('M540,330 L575,330 L575,233 L950,233 L950,300 L980,300', 'wrg', $anyOn($wrgPumps));

        // ---------- Verbraucher ----------
        $circ = [
            ['Kreis 1 · links', 270, 'SupplyTempID', 'ReturnTempID', 'FlowLeftID', $d['qLeft'], 'Kreis 1', 700],
            ['Kreis 2 · rechts', 735, 'SupplyTemp2ID', 'ReturnTemp2ID', 'FlowRightID', $d['qRight'], 'Kreis 2', 840],
        ];
        foreach ($circ as $ci => [$title, $x, $vlP, $rlP, $flP, $q, $lk, $px]) {
            $vl = $this->read($vlP);
            $rl = $this->read($rlP);
            $fl = $this->read($flP);
            $lp = $loop($lk);
            $svg .= "<g class='hit' data-d='circuit:" . ($ci + 1) . "'>" . sprintf("<rect class='card' x='%d' y='600' width='440' height='175' rx='12'/>", $x);
            $svg .= sprintf("<text class='t-md' x='%d' y='628'>%s</text><text class='t-xl' x='%d' y='668'>%s</text>", $x + 18, $e($title), $x + 18, $q !== null ? $n($q, 0) . ' kW' : '–');
            $stats = [['Vorlauf', $vl !== null ? $n($vl) . ' °C' : '–'], ['Rücklauf', $rl !== null ? $n($rl) . ' °C' : '–'],
                ['Spreizung', ($vl !== null && $rl !== null) ? $n($rl - $vl, 2) . ' K' : '–'], ['Durchfluss', $fl !== null ? $n($fl) . ' m³/h' : '–']];
            foreach ($stats as $k => [$lbl, $val]) {
                $sx = $x + 18 + $k * 106;
                $svg .= sprintf("<text class='t-xs mut' x='%d' y='710'>%s</text><text class='t-md' x='%d' y='732'>%s</text>", $sx, $lbl, $sx, $e($val));
            }
            if ($lp) {
                $svg .= sprintf("<text class='t-xs mut' x='%d' y='760'>Sollwert Vorlauf %s °C · Abweichung %s K</text>", $x + 18, $n($lp['sp'], 2),
                    $lp['act'] !== null ? (($lp['act'] - $lp['sp'] > 0 ? '+' : '') . $n($lp['act'] - $lp['sp'], 2)) : '–');
            }
            $svg .= '</g>';
            $svgBack .= $pipe(sprintf('M%d,500 L%d,580 L%d,580 L%d,600', $px, $px, $x + 220, $x + 220), 'cons', $wkOn);
        }

        // ---------- Legende ----------
        $lg = [['warm', 'Kondensation (warm)'], ['cold', 'Kaltwasser'], ['free', 'Freikühlung'], ['cons', 'Werkzeugkühlung'], ['wrg', 'Wärmerückgewinnung']];
        foreach ($lg as $k => [$kind, $txt]) {
            $yy = 600 + $k * 22;
            $svg .= sprintf("<path class='pipe lgd k-%s' d='M28,%d L60,%d'/><text class='t-xs' x='70' y='%d'>%s</text>", $kind, $yy, $yy, $yy + 4, $txt);
        }
        $svg .= "<text class='t-xs mut' x='28' y='778'>FU % = Stellwert Druckregler (gemeinsam)</text>" . $iSvg(218, 774, 'fu');
        foreach ([['on', 'Ein'], ['off', 'Aus'], ['lck', 'Sperre'], ['flt', 'Störung']] as $k => [$c, $txt]) {
            $xx = 28 + ($k % 2) * 95;
            $yy = 718 + intdiv($k, 2) * 22;
            $svg .= sprintf("<circle class='ld f-%s' cx='%d' cy='%d' r='6'/><text class='t-xs' x='%d' y='%d'>%s</text>", $c, $xx + 6, $yy, $xx + 18, $yy + 4, $txt);
        }

        // ---------- Kopf ----------
        $pillSt = [self::L_OK => 'p-ok', self::L_INFO => 'p-info', self::L_WARN => 'p-pruefen', self::L_FAULT => 'p-krit'][$d['level']];
        // =========================================================================
        // Hochkant-Ansicht für Smartphones (< 640 px): Bereiche untereinander, je eigene SVG (Breite 360)
        // =========================================================================
        $stText = ['on' => 'in Betrieb', 'off' => 'aus', 'fault' => 'Störung', 'locked' => 'gesperrt', 'unknown' => '–'];
        $short = static fn (string $nm) => preg_match('/\b(P\d{3})\b/', $nm, $mm) ? $mm[1] : (preg_match('/(P[A-Z]{2}\d{2})[-_][A-Z]{2}00(\d)/', $nm, $mm) ? $mm[1] . '.' . $mm[2] : $nm);
        $mob = [];

        // A: Freikühler, Dachlüfter, Außentemperatur
        $a = '';
        $gi = 0;
        foreach ($fanGroups as $g => $list) {
            if ($gi > 1) {
                break;
            }
            $x0 = 6 + $gi * 180;
            $lp = $loop($g);
            $a .= $hit('freecool', sprintf("<text class='t-md' x='%d' y='15'>%s</text><text class='t-xs mut' x='%d' y='29'>%d/%d Lüfter%s</text>",
                $x0, $e($g), $x0, $cntOn($list), count($list), $lp ? ' · RL ' . $n($lp['act']) . ' / SW ' . $n($lp['sp']) : ''));
            foreach (array_values($list) as $k => $f) {
                $a .= $fan($x0 + 13 + ($k % 6) * 28, 50 + intdiv($k, 6) * 27, 11.5, $f['state'], $f['name'], $aggKey($f));
            }
            $a .= sprintf("<rect class='coil' x='%d' y='92' width='166' height='6' rx='3'/>", $x0);
            $gi++;
        }
        if (count($roof)) {
            $a .= "<text class='t-xs mut' x='6' y='121'>Dachlüfter " . $cntOn($roof) . '/' . count($roof) . '</text>';
            foreach ($roof as $k => $f) {
                $a .= $fan(104 + $k * 29, 117, 11.5, $f['state'], $f['name'], $aggKey($f));
            }
        }
        $a .= "<text class='t-xs frostt' x='354' y='121' text-anchor='end'>außen " . $n($this->read('OutdoorTempID')) . ' °C</text>';
        $mob[] = ['Freikühler & Dachlüfter', 134, $a];

        // B: Kältemaschinen
        $b = '';
        foreach ($chillers as $k => $c) {
            $y = 2 + $k * 50;
            $b .= "<g class='hit' data-d='" . $aggKey($c) . "'>" . sprintf("<rect class='card' x='1' y='%d' width='358' height='44' rx='10'/>", $y);
            $b .= sprintf("<g class='km f-%s' transform='translate(24,%d)'><circle r='13'/><path d='M0,-7 V7 M-6,-3.5 L6,3.5 M-6,3.5 L6,-3.5'/></g>", $st[$c['state']] ?? 'off', $y + 22);
            $b .= sprintf("<text class='t-md' x='46' y='%d'>%s%s</text><text class='t-xs mut' x='46' y='%d'>%s%s</text>", $y + 19, $e($c['name']),
                ($c['label'] ?? '') !== '' ? " <tspan class='t-xs lbl'>" . $e($this->shortLabel($c['label'], 18)) . '</tspan>' : '', $y + 34,
                $stText[$c['state']], $c['sp'] !== null ? ' · SW ' . $n($c['sp']) . ' °C' : '');
            $b .= sprintf("<text class='t-md' x='350' y='%d' text-anchor='end'>%s</text>", $y + 27,
                $c['p'] !== null ? $n($c['p']) . ' kW' : ($c['state'] === 'on' ? 'Ein' : 'Aus')) . '</g>';
            if (preg_match('/PCD(\d{2})/', $c['name'], $mm)) {
                foreach ($byName('/PCC' . $mm[1] . '/') as $pp) {
                    $b .= $pump(250, $y + 22, $pp, '');
                }
            }
        }
        $mob[] = ['Kältemaschinen', 2 + max(1, count($chillers)) * 50, $b];

        // C: Kondensation
        $c3 = $hit($loopIdx('Kondensation'), $tank(4, 6, 200, 70, null, 0, 0, 'Tank Kondensation PCD12', $kond ? $n($kond['act']) . ' °C' : '–', $kond ? 'Soll ' . $n($kond['sp']) . ' °C' : ''));
        foreach ($heat as $k => $h) {
            $c3 .= sprintf("<g class='htr f-%s' transform='translate(%d,24)' data-d='" . $aggKey($h) . "'><title>%s</title><rect x='-14' y='-10' width='28' height='20' rx='6'/><path d='M-8,0 l4,-5 l4,5 l4,-5 l4,5'/></g>",
                $st[$h['state']] ?? 'off', 236 + $k * 38, $e($h['name']));
        }
        if (count($heat)) {
            $c3 .= "<text class='t-xs mut' x='218' y='52'>Defizitbeheizung</text>";
        }
        foreach ([['PCR12', 4], ['PCR13', 186]] as [$mx, $x]) {
            $v = $actuator($mx);
            if ($v !== null) {
                $c3 .= "<g class='hit' data-d='" . $actIdx($mx) . "'>" . sprintf("<text class='t-xs mut' x='%d' y='98'>Mischer %s</text><rect class='mb' x='%d' y='105' width='120' height='6' rx='3'/><rect class='mf%s' x='%d' y='105' width='%.1F' height='6' rx='3'/><text class='t-xs b' x='%d' y='112' text-anchor='end'>%s %%</text>",
                    $x, $mx, $x, $v >= 99 ? ' warn' : '', $x, 120 * max(0, min(100, $v)) / 100, $x + 168, $n($v, 0)) . '</g>';
            }
        }
        foreach ($kPumps as $k => $pp) {
            $c3 .= $pump(30 + $k * 66, 146, $pp, $short($pp['name']));
        }
        $mob[] = ['Kondensation / Freikühlung', 182, $c3];

        // D: Werkzeugkühlung – Tanks, Saug-/Drucksammler, Pumpen mit FU
        $d4 = '';
        foreach ([['PCD31', 4], ['PCD51', 186]] as [$t, $x]) {
            $l = $limit($t);
            $lv = $l['v'] ?? null;
            $d4 .= $hit('tanks', $tank($x, 4, 170, 74, $lv, (float) ($l['min'] ?? 0), (float) ($l['max'] ?? 0), 'Tank ' . $t, $lv !== null ? $n($lv, 0) . ' cm' : '–', ''));
        }
        $d4 .= $pipe('M89,78 L89,98', 'cold', $wkOn) . $pipe('M271,78 L271,98', 'cold', $wkOn) . $pipe('M40,98 L330,98', 'cold', $wkOn) . $pipe('M40,212 L330,212', 'cons', $wkOn);
        $d4 .= "<text class='t-xs mut' x='2' y='102'>Saug</text><text class='t-xs mut' x='2' y='216'>Druck</text>";
        foreach ($wkPumps as $k => $pp) {
            $bx = 70 + $k * 110;
            $on = $pp['state'] === 'on';
            $d4 .= $pipe("M$bx,98 L$bx,212", $on ? 'cons' : 'cold', $on);
            $d4 .= $pump($bx, 122, $pp, '');
            $pct = ($on && $fu !== null) ? max(0.0, min(100.0, $fu)) : null;
            $d4 .= sprintf("<g class='fu f-%s' data-d='pressure'><title>%s</title><rect class='fbx' x='%d' y='146' width='84' height='30' rx='8'/><text class='t-xs' x='%d' y='162'>FU %d</text><text class='t-xs b' x='%d' y='162' text-anchor='end'>%s</text><rect class='fub' x='%d' y='168' width='72' height='3' rx='1.5'/><rect class='fuf' x='%d' y='168' width='%.1F' height='3' rx='1.5'/></g>",
                $st[$pp['state']] ?? 'off', $e($pp['name']), $bx - 42, $bx - 35, $k + 1, $bx + 35, $pct !== null ? $n($pct, 1) . ' %' : ($pp['state'] === 'fault' ? 'Stör.' : 'aus'), $bx - 36, $bx - 36, 72 * ($pct ?? 0) / 100);
        }
        $d4 .= "<g class='gauge' data-d='pressure' transform='translate(343,212)'><circle r='10'/><path d='M0,0 L5,-5'/></g>";
        $d4 .= "<g class='hit' data-d='pressure'>" . $badge(180, 246, $n($this->read('SupplyPressureID'), 2) . ' bar' . ($psp !== null ? ' · SW ' . $n($this->scaleRaw($this->ReadPropertyInteger('PressureSetpointID'), $psp, $this->ReadPropertyFloat('PressureSetpointFactor')), 2) . ' bar' : '')) . '</g>';
        $mob[] = ['Werkzeugkühlung', 256, $d4];

        // E: Wärmerückgewinnung
        $e5 = $hit('tanks', $tank(4, 4, 190, 66, $wrgLevel, $this->ReadPropertyFloat('TankLevelMin'), $this->ReadPropertyFloat('TankLevelMax'),
            'Tank WRG PCD21', $wrgLevel !== null ? $n($wrgLevel, 0) . ' cm' : '–', $n($this->read('TankTempID')) . ' °C'));
        if (count($lh)) {
            $e5 .= sprintf("<text class='t-xs mut' x='206' y='12'>Luftheizgeräte %d/%d</text>", $cntOn($lh), count($lh));
            foreach ($lh as $k => $f) {
                $e5 .= $fan(218 + ($k % 3) * 28, 32 + intdiv($k, 3) * 27, 11, $f['state'], $f['name'], $aggKey($f));
            }
        }
        foreach ($wrgPumps as $k => $pp) {
            $e5 .= $pump(322, 20 + $k * 40, $pp, $short($pp['name']));
        }
        $mob[] = ['Wärmerückgewinnung', 98, $e5];

        // F: Verbraucher Werkzeugkühlung
        $f6 = '';
        foreach ($circ as $k => [$title2, , $vlP, $rlP, $flP, $q, $lk]) {
            $y = 2 + $k * 84;
            $vl = $this->read($vlP);
            $rl = $this->read($rlP);
            $fl = $this->read($flP);
            $f6 .= "<g class='hit' data-d='circuit:" . ($k + 1) . "'>" . sprintf("<rect class='card' x='1' y='%d' width='358' height='78' rx='10'/><text class='t-md' x='14' y='%d'>%s</text><text class='t-lg' x='348' y='%d' text-anchor='end'>%s</text>",
                $y, $y + 22, $e($title2), $y + 25, $q !== null ? $n($q, 0) . ' kW' : '–');
            $vals2 = [['VL', $vl !== null ? $n($vl) . ' °C' : '–'], ['RL', $rl !== null ? $n($rl) . ' °C' : '–'],
                ['ΔT', ($vl !== null && $rl !== null) ? $n($rl - $vl, 2) . ' K' : '–'], ['Durchfluss', $fl !== null ? $n($fl, 0) . ' m³/h' : '–']];
            foreach ($vals2 as $j => [$lbl, $val]) {
                $f6 .= sprintf("<text class='t-xs mut' x='%d' y='%d'>%s</text><text class='t-sm b' x='%d' y='%d'>%s</text>", 14 + $j * 86, $y + 46, $lbl, 14 + $j * 86, $y + 64, $e($val));
            }
            $f6 .= '</g>';
        }
        $mob[] = ['Verbraucher Werkzeugkühlung', 2 + count($circ) * 84, $f6];

        $mobInfo = ['Freikühler & Dachlüfter' => 'z_free', 'Kältemaschinen' => 'z_chillers', 'Kondensation / Freikühlung' => 'z_kond',
            'Werkzeugkühlung' => 'z_wk', 'Wärmerückgewinnung' => 'z_wrg', 'Verbraucher Werkzeugkühlung' => 'z_cons'];
        $mobHtml = '';
        foreach ($mob as [$mt, $mh, $content]) {
            $mobHtml .= "<div class='mc'><div class='mt'>" . $e($mt) . (isset($mobInfo[$mt]) ? self::info($mobInfo[$mt]) : '') . "</div><svg viewBox='0 0 360 $mh' xmlns='http://www.w3.org/2000/svg'>$content</svg></div>";
        }

        $title = $e($this->ReadPropertyString('TileTitle'));
        $mode = self::MODE_TEXT[$d['mode']];
        $stTxt = self::LEVEL_TEXT[$d['level']];
        $stand = date('d.m.Y H:i', $d['now']);
        $font = $this->fontCSS();
        $anim = $this->ReadPropertyBoolean('SchemaAnimation') ? '' : ' noanim';
        $iSchema = self::info('schema');
        $swSc = self::viewSwitch('sc');

        return <<<HTML
<style>
  $font
  :root{--bg:#ffffff;--tile:#eef3fa;--line:#e4e8ef;--txt:#1e2a3b;--mut:#5d6778;
    --ok:#16a34a;--pruefen:#e8790c;--krit:#e5484d;--info:#2f6fe4;--off:#9aa3b2;--free:#06b6d4;--wrg:#f59e0b}
  *{box-sizing:border-box;margin:0;padding:0}
  html,body{height:100%;background:transparent}
  .w{container-type:inline-size;min-height:100%;background:var(--bg);color:var(--txt);border-radius:16px;
     padding:clamp(10px,2.5cqi,20px);font-family:'Poppins',"Segoe UI",Roboto,-apple-system,sans-serif;font-size:13px}
  .hd{display:flex;flex-wrap:wrap;align-items:center;gap:6px 12px;margin-bottom:10px}
  .hd h1{font-size:clamp(16px,3.5cqi,22px);font-weight:700;letter-spacing:-.2px;flex:1 1 auto}
  .hd .stand{color:var(--mut);font-size:12px}
  .pill{display:inline-block;border-radius:999px;padding:3px 10px;font-size:11.5px;font-weight:600;white-space:nowrap}
  .pill::before{content:"● ";font-size:9px;vertical-align:1px}
  .p-ok{background:#e3f5e8;color:#15803d} .p-pruefen{background:#fdf1c7;color:#9a5b00} .p-krit{background:#fde4e4;color:#c0262c}
  .p-off{background:#eceff3;color:#6b7385} .p-info{background:#e3ecfd;color:#2456b8}
  .sc{overflow-x:auto}
  .vsw{display:none;gap:3px;background:#eef1f6;border-radius:999px;padding:3px}
  .vsw button{border:0;background:transparent;color:var(--mut);font:600 11.5px 'Poppins',sans-serif;border-radius:999px;padding:3px 11px;cursor:pointer}
  .vsw button.on{background:#ffffff;color:#2456b8;box-shadow:0 1px 3px rgba(30,42,59,.12)}
  .ibtn{display:none} g.ibtn circle{fill:#eef1f6;stroke:#d5dbe4} g.ibtn text{font:italic 700 11px Georgia,serif;fill:var(--mut)}
  span.ibtn{width:17px;height:17px;border-radius:50%;background:#eef1f6;color:var(--mut);font:italic 700 11px/17px Georgia,serif;text-align:center;margin-left:6px;vertical-align:1px}
  .hb{display:none;border-radius:999px;padding:3px 10px;font-size:11.5px;font-weight:600;background:#e3ecfd;color:#2456b8;white-space:nowrap}
  svg{display:block;width:100%;min-width:760px;height:auto;font-family:inherit}
  .zone{fill:#f6f8fc;stroke:var(--line)} .zt{fill:var(--mut);font-weight:600}
  .card{fill:#ffffff;stroke:var(--line)}
  .t-xs{font-size:10.5px} .t-sm{font-size:12px} .t-md{font-size:13.5px;font-weight:600} .t-lg{font-size:20px;font-weight:700} .t-xl{font-size:28px;font-weight:700}
  text{fill:var(--txt)} .mut{fill:var(--mut)} .b{font-weight:700} .lbl{fill:var(--info);font-weight:600}
  .frost{stroke:#b45309;stroke-width:1.5;stroke-dasharray:8 6;opacity:.6} .frostt{fill:#b45309}
  .pipe{fill:none;stroke-width:4;stroke-linecap:round;stroke-linejoin:round;opacity:.35}
  .pipe.lgd{opacity:.95}
  .pipe.flow{opacity:.95;stroke-dasharray:10 8;animation:fl 1.1s linear infinite}
  @keyframes fl{to{stroke-dashoffset:-18}}
  .k-warm{stroke:var(--krit)} .k-cold{stroke:var(--info)} .k-free{stroke:var(--free)} .k-cons{stroke:var(--ok)} .k-wrg{stroke:var(--wrg)}
  .fan .fb{fill:#e9eef5;stroke:#c9d2de} .fan .bl ellipse{fill:var(--off)} .fan .hub{fill:#ffffff;stroke:#c9d2de}
  .fan.f-on .fb{fill:#e3f5e8;stroke:var(--ok)} .fan.f-on .bl ellipse{fill:var(--ok)}
  .fan.f-on .bl{animation:sp 1.6s linear infinite;transform-box:fill-box;transform-origin:center}
  .fan.f-flt .fb{fill:#fde4e4;stroke:var(--krit)} .fan.f-flt .bl ellipse{fill:var(--krit)}
  .fan.f-lck .fb{fill:#fdf1c7;stroke:var(--pruefen)} .fan.f-lck .bl ellipse{fill:var(--pruefen)}
  @keyframes sp{to{transform:rotate(360deg)}}
  .coil{fill:#dfe6ef;stroke:#c9d2de}
  .pmp circle{fill:#ffffff;stroke:var(--off);stroke-width:2} .pmp path{fill:var(--off)}
  .pmp.f-on circle{stroke:var(--ok);fill:#e3f5e8} .pmp.f-on path{fill:var(--ok)}
  .pmp.f-flt circle{stroke:var(--krit);fill:#fde4e4} .pmp.f-flt path{fill:var(--krit)}
  .pmp.f-lck circle{stroke:var(--pruefen)} .pmp.f-lck path{fill:var(--pruefen)}
  .km circle{fill:#eceff3;stroke:var(--off);stroke-width:2} .km path{stroke:var(--off);stroke-width:2.2;stroke-linecap:round;fill:none}
  .km.f-on circle{fill:#e3ecfd;stroke:var(--info)} .km.f-on path{stroke:var(--info)}
  .km.f-flt circle{fill:#fde4e4;stroke:var(--krit)} .km.f-flt path{stroke:var(--krit)}
  .km.f-lck circle{fill:#fdf1c7;stroke:var(--pruefen)} .km.f-lck path{stroke:var(--pruefen)}
  .htr rect{fill:#eceff3;stroke:var(--off)} .htr path{fill:none;stroke:var(--off);stroke-width:1.8}
  .htr.f-on rect{fill:#fde4e4;stroke:var(--krit)} .htr.f-on path{stroke:var(--krit)}
  .htr.f-lck rect{fill:#fdf1c7;stroke:var(--pruefen)} .htr.f-lck path{stroke:var(--pruefen)}
  .tank{fill:#ffffff;stroke:#b8c4d3;stroke-width:1.5}
  .lv{fill:#cfe0fb} .lv.lv-warn{fill:#fde4c8} .mk{stroke:var(--mut);stroke-dasharray:3 3;opacity:.7}
  .mb{fill:#e4e8ef} [class^='mf']{fill:var(--info)} .mf.warn{fill:var(--pruefen)}
  .bdg rect{fill:var(--tile)} .bdg text{font-size:11px;font-weight:600}
  .fu .fbx{fill:#ffffff;stroke:var(--off);stroke-width:1.5} .fu .fub{fill:#e4e8ef} .fu .fuf{fill:var(--off)}
  .fu.f-on .fbx{stroke:var(--ok);fill:#f1faf3} .fu.f-on .fuf{fill:var(--ok)}
  .fu.f-flt .fbx{stroke:var(--krit);fill:#fde4e4}
  .gauge circle{fill:#ffffff;stroke:var(--mut);stroke-width:1.5} .gauge path{stroke:var(--krit);stroke-width:2;stroke-linecap:round}
  .ld{stroke-width:2}
  .mob{display:none}
  .mc{background:#f6f8fc;border:1px solid var(--line);border-radius:12px;padding:8px 8px 4px}
  .mt{font-size:11.5px;font-weight:600;color:var(--mut);margin:0 0 4px 4px}
  .mob svg{min-width:0}
  .noanim .pipe.flow,.noanim .fan.f-on .bl{animation:none}
  @media (prefers-reduced-motion:reduce){.pipe.flow,.fan.f-on .bl{animation:none}}
  /* Smartphone: Hochkant-Ansicht, kompakter Kopf, keine Animationen (Akku/CPU) */
  @container (max-width:640px){
    .desk{display:none}
    .mob{display:flex;flex-direction:column;gap:8px}
    .w{padding:10px;border-radius:12px}
    .hd{margin-bottom:8px;gap:4px 8px}
    .hd h1{font-size:15px}
    .hd .stand{font-size:10.5px;width:100%;order:3}
    .pill{font-size:10px;padding:2px 7px}
    .pipe.flow,.fan.f-on .bl{animation:none}
  } .ld.f-on{fill:var(--ok)} .ld.f-off{fill:var(--off)} .ld.f-lck{fill:var(--pruefen)} .ld.f-flt{fill:var(--krit)}
</style>
<div class="w$anim">
  <div class="hd">
    <h1>$title · Anlagenschema$iSchema</h1>
    $swSc
    <span class="pill $pillSt">$stTxt</span>
    <span class="pill p-info">$mode</span>
    <span class="hb" data-d="messages">Meldungsverlauf</span>
    <span class="stand">Stand $stand</span>
  </div>
  <div class="sc desk">
    <svg viewBox="0 0 1200 800" xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Anlagenschema Kältezentrale">
      $svgBack
      $svg
    </svg>
  </div>
  <div class="mob">$mobHtml</div>
</div>
HTML;
    }

    // =====================================================================
    // Ansicht „Kältemaschinen“: alle Maschinen auf einen Blick
    // =====================================================================

    /** Umschalter der Ansichten (nur in der Instanz-Kachel sichtbar). */
    private static function viewSwitch(string $active): string
    {
        $o = '<span class="vsw">';
        foreach (['ov' => 'Übersicht', 'sc' => 'Schema', 'km' => 'Kältemaschinen'] as $k => $t) {
            $o .= '<button type="button" data-v="' . $k . '"' . ($k === $active ? ' class="on"' : '') . ">$t</button>";
        }
        return $o . '</span>';
    }

    /**
     * Stromverbrauch je Kältemaschine (kWh) für heute, Monat, Jahr aus den Zählern.
     * Der Zählerstand zu Beginn eines Zeitraums kommt aus dem Archiv (letzter Wert davor), sonst ab erstem Lauf.
     */
    private function chillerEnergy(int $now): array
    {
        $base = json_decode($this->ReadAttributeString('KMBase'), true) ?: [];
        $keys = ['d' => date('Y-m-d', $now), 'm' => date('Y-m', $now), 'y' => date('Y', $now)];
        $starts = ['d' => strtotime(date('Y-m-d 00:00:00', $now)), 'm' => strtotime(date('Y-m-01 00:00:00', $now)), 'y' => strtotime(date('Y-01-01 00:00:00', $now))];
        $aid = $this->archiveID();
        $out = [];
        $changed = false;
        // Zähler: Kältemaschinen (Janitza) und Pumpen + Steuerung (EMU, Schlüssel „aux“)
        $meters = [];
        foreach ($this->getAggregates() as $i => $a) {
            if ($a['Type'] === self::TYPE_CHILLER && ($c = $this->aggCounter($a)) !== null) {
                $meters[$i] = [$a['CounterID'], $this->ReadPropertyFloat('ChillerCounterFactor'), $c];
            }
        }
        $emu = $this->ReadPropertyInteger('EnergyCounterID');
        if (($c = $this->readScaled('EnergyCounterID', 'EnergyCounterFactor')) !== null) {
            $meters['aux'] = [$emu, $this->ReadPropertyFloat('EnergyCounterFactor'), $c];
        }
        foreach ($meters as $i => [$vid, $f, $c]) {
            foreach ($keys as $p => $key) {
                $b = $base[$p][$i] ?? null;
                if (!is_array($b) || $b['k'] !== $key || $c < (float) $b['v'] - 0.01) {
                    $v = null;
                    if ($aid > 0 && AC_GetLoggingStatus($aid, $vid)) {
                        $rows = @AC_GetLoggedValues($aid, $vid, 0, $starts[$p], 1);
                        if (is_array($rows) && count($rows) && (float) $rows[0]['Value'] * $f <= $c) {
                            $v = (float) $rows[0]['Value'] * $f;
                        }
                    }
                    $b = ['k' => $key, 'v' => $v ?? $c, 'ex' => $v !== null];
                    $base[$p][$i] = $b;
                    $changed = true;
                }
                $out[$i][$p] = max(0.0, $c - (float) $b['v']);
                $out[$i][$p . 'x'] = (bool) $b['ex'];
            }
        }
        if ($changed) {
            $this->WriteAttributeString('KMBase', json_encode($base));
        }
        foreach ($out as $i => $e) {
            if ($i === 'aux') {
                $this->setValueIfChanged('AuxEToday', round($e['d'], 1));
                $this->setValueIfChanged('AuxEMonth', round($e['m'], 1));
                $this->setValueIfChanged('AuxEYear', round($e['y'], 1));
                continue;
            }
            $this->setValueIfChanged("A{$i}_EToday", round($e['d'], 1));
            $this->setValueIfChanged("A{$i}_EMonth", round($e['m'], 1));
            $this->setValueIfChanged("A{$i}_EYear", round($e['y'], 1));
        }
        return $out;
    }

    private function buildChillers(array $d): string
    {
        $e = static fn ($v) => htmlspecialchars((string) $v, ENT_QUOTES);
        $num = fn (?float $v, int $dg = 1) => $v === null ? '–' : $this->fmt($v, $dg);
        $en = $d['kmEnergy'] ?? [];
        $energy = function (?float $kwh): string {
            if ($kwh === null) {
                return '–';
            }
            return $kwh >= 10000 ? $this->fmt($kwh / 1000, 1) . ' MWh' : $this->fmt($kwh, 0) . ' kWh';
        };
        $chillers = array_values(array_filter($d['aggs'], static fn ($x) => $x['type'] === self::TYPE_CHILLER));
        $stTxt = ['on' => 'in Betrieb', 'off' => 'aus', 'fault' => 'Störung', 'locked' => 'gesperrt', 'unknown' => 'unbekannt'];
        $stPill = ['on' => 'p-ok', 'off' => 'p-off', 'fault' => 'p-krit', 'locked' => 'p-pruefen', 'unknown' => 'p-off'];
        $pKm = 0.0;
        $sum = ['d' => 0.0, 'm' => 0.0, 'y' => 0.0];
        $haveE = false;
        $run = 0;
        foreach ($chillers as $c) {
            $pKm += max(0.0, (float) ($c['p'] ?? 0));
            $run += $c['state'] === 'on' ? 1 : 0;
            if (isset($en[$c['idx']])) {
                $haveE = true;
                foreach ($sum as $k => $v) {
                    $sum[$k] += $en[$c['idx']][$k];
                }
            }
        }
        // Pumpen + Steuerung (EMU)
        $pAux = $d['pAux'] !== null ? max(0.0, (float) $d['pAux']) : null;
        $ea = $en['aux'] ?? null;
        if ($ea !== null) {
            $haveE = true;
            foreach ($sum as $k => $v) {
                $sum[$k] += $ea[$k];
            }
        }
        $pTot = $pKm + (float) ($pAux ?? 0.0);
        $shareOf = static fn (?array $x, string $k) => ($x !== null && $sum[$k] > 0) ? (int) round($x[$k] / $sum[$k] * 100) : null;
        $auxShare = $shareOf($ea, 'm');
        $ico = self::DETAIL_ICON;
        // Kennzahlen oben
        $kpi = static fn (string $l, string $v, string $s = '', string $key = '') => "<div class='tile'" . ($key !== '' ? " data-d='$key'" : '') . "><div class='lbl'>$l</div><div class='kzv'>$v</div>" . ($s !== '' ? "<div class='sub'>$s</div>" : '') . '</div>';
        $kpis = $kpi('Leistung gesamt' . self::info('km_total') . $ico, $num($pTot, 1) . ' kW', 'Kältemaschinen ' . $num($pKm, 1) . ' · Pumpen ' . $num($pAux, 1) . ' kW', 'chillers');
        $auxPart = static fn (string $k) => ($ea !== null && $sum[$k] > 0) ? 'davon Pumpen + Steuerung ' . (int) round($ea[$k] / $sum[$k] * 100) . ' %' : '';
        $kpis .= $kpi('Strom heute', $haveE ? $energy($sum['d']) : '–', $auxPart('d'), 'chillers@24h');
        $kpis .= $kpi('Strom Monat', $haveE ? $energy($sum['m']) : '–', $auxPart('m'), 'chillers@30d');
        $kpis .= $kpi('Strom Jahr', $haveE ? $energy($sum['y']) : '–', $auxPart('y'), 'chillers@12m');
        $kpis .= $kpi('EER Erzeugung / System', ($d['eerGen'] > 0 ? $this->fmt($d['eerGen'], 2) : '–') . ' / ' . ($d['eerSys'] > 0 ? $this->fmt($d['eerSys'], 2) : '–'), 'Kälte ' . $num($d['cooling'], 0) . ' kW', 'eer');

        // Karten je Maschine
        $cards = '';
        $maxM = 0.0;
        foreach ($chillers as $c) {
            $maxM = max($maxM, (float) ($en[$c['idx']]['m'] ?? 0));
        }
        $maxM = max($maxM, (float) ($ea['m'] ?? 0));
        $cmp = '';
        foreach ($chillers as $c) {
            $i = $c['idx'];
            $st = $c['state'];
            $p = (float) ($c['p'] ?? 0);
            $share = $pTot > 0 ? $p / $pTot * 100 : 0.0;
            $hrs = $this->hasIdent("A{$i}_Hours") ? (float) $this->GetValue("A{$i}_Hours") : null;
            $rt = $this->hasIdent("A{$i}_HoursToday") ? (float) $this->GetValue("A{$i}_HoursToday") : null;
            $stt = $this->hasIdent("A{$i}_StartsToday") ? (int) $this->GetValue("A{$i}_StartsToday") : null;
            $ce = $en[$i] ?? null;
            $part = static fn (string $k) => ($shareOf($ce, $k) !== null) ? ' <span class="pc">' . $shareOf($ce, $k) . ' %</span>' : '';
            $cards .= "<div class='kmc s-$st' data-d='agg:$i'>"
                . "<div class='kh'><span class='kic'><svg viewBox='-20 -20 40 40'><circle r='17'/><path d='M0,-10 V10 M-9,-5 L9,5 M-9,5 L9,-5'/></svg></span>"
                . "<span class='kn'><b>" . $e($c['name']) . '</b>' . (($c['label'] ?? '') !== '' ? "<span class='kl'>" . $e($c['label']) . '</span>' : '') . '</span>'
                . "<span class='pill " . $stPill[$st] . "'>" . $stTxt[$st] . "</span>$ico</div>"
                . "<div class='kp'><span class='kpv'>" . ($c['p'] !== null ? $num($p, 1) . ' kW' : '–') . "</span><span class='kps'>" . ($pTot > 0 && $p > 0 ? $num($share, 0) . ' % der Leistung' : 'keine Leistung') . '</span></div>'
                . "<div class='kbar'><span style='width:" . max(0, min(100, (int) round($share))) . "%'></span></div>"
                . "<div class='kg'>"
                . '<div><span>Sollwert</span><b>' . ($c['sp'] !== null ? $num($c['sp'], 1) . ' °C' : '–') . '</b></div>'
                . '<div><span>Laufzeit heute</span><b>' . ($rt !== null ? $num($rt, 1) . ' h' : '–') . '</b></div>'
                . '<div><span>Starts heute</span><b>' . ($stt !== null ? (string) $stt : '–') . '</b></div>'
                . '<div><span>Betriebsstunden</span><b>' . ($hrs !== null ? $num($hrs, 0) . ' h' : '–') . '</b></div>'
                . '</div>'
                . "<div class='ke'><div class='keh'>Stromverbrauch</div>"
                . '<div><span>heute</span><b>' . $energy($ce['d'] ?? null) . $part('d') . '</b></div>'
                . '<div><span>Monat</span><b>' . $energy($ce['m'] ?? null) . $part('m') . '</b></div>'
                . '<div><span>Jahr</span><b>' . $energy($ce['y'] ?? null) . $part('y') . '</b></div>'
                . ($ce !== null && !$ce['yx'] ? "<div class='kn2'>Jahr ab Start der Auswertung (kein Archivwert)</div>" : '')
                . '</div></div>';
            if ($ce !== null) {
                $w = $maxM > 0 ? (int) round($ce['m'] / $maxM * 100) : 0;
                $cmp .= "<div class='cr' data-d='agg:$i'><span class='cn'>" . $e($c['name']) . (($c['label'] ?? '') !== '' ? ' <i>' . $e($c['label']) . '</i>' : '') . "</span><span class='cb'><span class='s-$st' style='width:{$w}%'></span></span><span class='cv'>" . $energy($ce['m']) . '</span></div>';
            }
        }
        $pumps = array_values(array_filter($d['aggs'], static fn ($x) => $x['type'] === self::TYPE_PUMP));
        $pOn = count(array_filter($pumps, static fn ($x) => $x['state'] === 'on'));
        $pFlt = count(array_filter($pumps, static fn ($x) => $x['state'] === 'fault'));
        $fans = array_values(array_filter($d['aggs'], static fn ($x) => $x['type'] === self::TYPE_FAN));
        $fOn = count(array_filter($fans, static fn ($x) => $x['state'] === 'on'));
        $auxSt = $pFlt > 0 ? 'fault' : ($pOn > 0 ? 'on' : 'off');
        $auxPill = $pFlt > 0 ? "<span class='pill p-krit'>$pFlt Störung</span>" : "<span class='pill " . ($pOn > 0 ? 'p-ok' : 'p-off') . "'>$pOn von " . count($pumps) . ' Pumpen</span>';
        $pShare = $pTot > 0 && $pAux !== null ? $pAux / $pTot * 100 : 0.0;
        $epart = static fn (string $k) => ($shareOf($ea, $k) !== null) ? ' <span class="pc">' . $shareOf($ea, $k) . ' %</span>' : '';
        $cards .= "<div class='kmc s-$auxSt aux' data-d='emu'>"
            . "<div class='kh'><span class='kic'><svg viewBox='-20 -20 40 40'><circle r='17'/><path class='tri' d='M-6,-9 L10,0 L-6,9 Z'/></svg></span>"
            . "<span class='kn'><b>Pumpen + Steuerung</b><span class='kl'>EMU-Zähler</span></span>$auxPill$ico</div>"
            . "<div class='kp'><span class='kpv'>" . ($pAux !== null ? $num($pAux, 1) . ' kW' : '–') . "</span><span class='kps'>" . ($pTot > 0 && $pAux !== null ? $num($pShare, 0) . ' % der Leistung' : '') . '</span></div>'
            . "<div class='kbar'><span style='width:" . max(0, min(100, (int) round($pShare))) . "%'></span></div>"
            . "<div class='kg'>"
            . '<div><span>Pumpen in Betrieb</span><b>' . $pOn . ' / ' . count($pumps) . '</b></div>'
            . '<div><span>Lüfter in Betrieb</span><b>' . $fOn . ' / ' . count($fans) . '</b></div>'
            . '<div><span>cos φ</span><b>' . ($this->hasIdent('PowerFactorAvg') ? $num((float) $this->GetValue('PowerFactorAvg'), 3) : '–') . '</b></div>'
            . '<div><span>Anteil am Strom</span><b>' . ($auxShare !== null ? $auxShare . ' %' : '–') . '</b></div>'
            . '</div>'
            . "<div class='ke'><div class='keh'>Stromverbrauch</div>"
            . '<div><span>heute</span><b>' . $energy($ea['d'] ?? null) . $epart('d') . '</b></div>'
            . '<div><span>Monat</span><b>' . $energy($ea['m'] ?? null) . $epart('m') . '</b></div>'
            . '<div><span>Jahr</span><b>' . $energy($ea['y'] ?? null) . $epart('y') . '</b></div>'
            . ($ea !== null && !$ea['yx'] ? "<div class='kn2'>Jahr ab Start der Auswertung (kein Archivwert)</div>" : '')
            . '</div></div>';
        if ($ea !== null) {
            $w = $maxM > 0 ? (int) round($ea['m'] / $maxM * 100) : 0;
            $cmp .= "<div class='cr' data-d='emu'><span class='cn'>Pumpen + Steuerung</span><span class='cb'><span class='s-aux' style='width:{$w}%'></span></span><span class='cv'>" . $energy($ea['m']) . '</span></div>';
        }
        $cmpCard = $cmp !== '' ? "<div class='card'><h2 data-d='chillers@30d'>Verbrauch im Monat im Vergleich" . self::info('km_cmp') . "$ico</h2><div class='cmp'>$cmp</div></div>" : '';

        $title = $e($this->ReadPropertyString('TileTitle'));
        $sw = self::viewSwitch('km');
        $iKm = self::info('km');
        $stand = date('d.m.Y H:i', $d['now']);
        $pillAnl = $run > 0 ? 'p-ok' : 'p-off';
        $anzahl = count($chillers);
        $font = $this->fontCSS();
        return <<<HTML
<style>
  $font
  :root{--bg:#ffffff;--tile:#eef3fa;--head:#eef1f6;--line:#e4e8ef;--txt:#1e2a3b;--mut:#5d6778;
    --ok:#16a34a;--pruefen:#e8790c;--krit:#e5484d;--info:#2f6fe4;--off:#9aa3b2}
  *{box-sizing:border-box;margin:0;padding:0}
  html,body{height:100%;background:transparent}
  .w{container-type:inline-size;min-height:100%;background:var(--bg);color:var(--txt);border-radius:16px;
     padding:clamp(10px,3cqi,20px);font-family:'Poppins',"Segoe UI",Roboto,-apple-system,sans-serif;font-size:13px}
  .hd{display:flex;flex-wrap:wrap;align-items:center;gap:6px 12px;margin-bottom:14px}
  .hd h1{font-size:clamp(16px,4cqi,22px);font-weight:700;letter-spacing:-.2px;flex:1 1 auto}
  .hd .stand{color:var(--mut);font-size:12px}
  .pill{display:inline-block;border-radius:999px;padding:3px 10px;font-size:11.5px;font-weight:600;white-space:nowrap}
  .pill::before{content:"● ";font-size:9px;vertical-align:1px}
  .p-ok{background:#e3f5e8;color:#15803d} .p-pruefen{background:#fdf1c7;color:#9a5b00} .p-krit{background:#fde4e4;color:#c0262c}
  .p-off{background:#eceff3;color:#6b7385} .p-info{background:#e3ecfd;color:#2456b8}
  .vsw{display:none;gap:3px;background:#eef1f6;border-radius:999px;padding:3px}
  .vsw button{border:0;background:transparent;color:var(--mut);font:600 11.5px 'Poppins',sans-serif;border-radius:999px;padding:3px 11px;cursor:pointer}
  .vsw button.on{background:#ffffff;color:#2456b8;box-shadow:0 1px 3px rgba(30,42,59,.12)}
  .dbtn,.ibtn{display:none}
  .dbtn{width:17px;height:17px;border-radius:5px;background:#e3ecfd;align-items:center;justify-content:center;margin-left:6px;vertical-align:-3px;flex:none}
  .dbtn svg{width:11px;height:11px;fill:none;stroke:var(--info);stroke-width:2;stroke-linecap:round;stroke-linejoin:round}
  .ibtn{width:17px;height:17px;border-radius:50%;background:#eef1f6;color:var(--mut);font:italic 700 11px/17px Georgia,serif;text-align:center;margin-left:6px;vertical-align:1px;flex:none;align-items:center;justify-content:center}
  .kpis{display:grid;gap:10px;grid-template-columns:repeat(5,minmax(0,1fr));margin-bottom:12px}
  .tile{background:var(--tile);border-radius:12px;padding:12px 14px;min-width:0}
  .lbl{color:var(--mut);font-size:12px;display:flex;align-items:center;white-space:nowrap}
  .kzv{font-size:clamp(17px,3.4cqi,24px);font-weight:700;margin-top:2px;white-space:nowrap}
  .sub{color:var(--mut);font-size:11px;margin-top:2px}
  .kms{display:grid;gap:12px;grid-template-columns:repeat(auto-fit,minmax(270px,1fr))}
  .kmc{border:1px solid var(--line);border-radius:14px;padding:14px 16px;min-width:0;border-top:4px solid var(--off)}
  .kmc.s-on{border-top-color:var(--ok)} .kmc.s-fault{border-top-color:var(--krit)} .kmc.s-locked{border-top-color:var(--pruefen)}
  .kh{display:flex;align-items:center;gap:10px}
  .kic svg{width:36px;height:36px;display:block}
  .kic circle{fill:#eceff3;stroke:var(--off);stroke-width:2} .kic path{stroke:var(--off);stroke-width:2.2;stroke-linecap:round;fill:none}
  .s-on .kic circle{fill:#e3ecfd;stroke:var(--info)} .s-on .kic path{stroke:var(--info)}
  .s-fault .kic circle{fill:#fde4e4;stroke:var(--krit)} .s-fault .kic path{stroke:var(--krit)}
  .s-locked .kic circle{fill:#fdf1c7;stroke:var(--pruefen)} .s-locked .kic path{stroke:var(--pruefen)}
  .kic path.tri{fill:var(--off);stroke:none} .aux.s-on .kic circle{fill:#e3f5e8;stroke:var(--ok)} .aux.s-on .kic path.tri{fill:var(--ok)} .aux.s-fault .kic path.tri{fill:var(--krit)}
  .aux.s-on{border-top-color:var(--ok)} .aux .kbar span{background:#8a6dff} .cb .s-aux{background:#8a6dff}
  .kn{flex:1;min-width:0;display:flex;flex-direction:column;line-height:1.25}
  .kn b{font-size:15px} .kl{color:var(--info);font-weight:600;font-size:12px;white-space:nowrap;overflow:hidden;text-overflow:ellipsis}
  .kp{display:flex;align-items:baseline;justify-content:space-between;gap:8px;margin-top:12px}
  .kpv{font-size:clamp(22px,5cqi,30px);font-weight:700;letter-spacing:-.4px}
  .s-off .kpv,.s-unknown .kpv{color:var(--mut)}
  .kps{color:var(--mut);font-size:11.5px;white-space:nowrap}
  .kbar{height:7px;border-radius:4px;background:#eef1f6;overflow:hidden;margin-top:6px}
  .kbar span{display:block;height:100%;background:var(--info);border-radius:4px}
  .kg{display:grid;grid-template-columns:repeat(2,minmax(0,1fr));gap:6px 12px;margin-top:12px}
  .kg div,.ke div{display:flex;justify-content:space-between;gap:8px;font-size:12px;min-width:0}
  .kg span,.ke span{color:var(--mut);white-space:nowrap}
  .kg b,.ke b{white-space:nowrap}
  .ke{background:var(--tile);border-radius:10px;padding:9px 12px;margin-top:12px;display:flex;flex-direction:column;gap:5px}
  .keh{font-size:11.5px;font-weight:600;color:var(--mut)}
  .ke .pc{color:var(--mut);font-weight:500;font-size:11px;margin-left:4px}
  .kn2{font-size:10.5px!important;color:var(--mut)}
  .card{border:1px solid var(--line);border-radius:12px;overflow:hidden;margin-top:12px}
  .card h2{font-size:14px;font-weight:700;padding:12px 14px 8px;display:flex;align-items:center}
  .cmp{padding:4px 14px 12px;display:flex;flex-direction:column;gap:8px}
  .cr{display:grid;grid-template-columns:minmax(0,170px) minmax(0,1fr) 90px;gap:10px;align-items:center;font-size:12px}
  .cn{white-space:nowrap;overflow:hidden;text-overflow:ellipsis} .cn i{font-style:normal;color:var(--info);font-weight:600}
  .cb{height:12px;background:#eef1f6;border-radius:6px;overflow:hidden}
  .cb span{display:block;height:100%;border-radius:6px;background:var(--off)} .cb .s-on{background:var(--info)} .cb .s-fault{background:var(--krit)}
  .cv{text-align:right;font-weight:700;white-space:nowrap}
  @container (max-width:900px){ .kpis{grid-template-columns:repeat(3,minmax(0,1fr))} }
  @container (max-width:520px){
    .w{font-size:11.5px;padding:10px;border-radius:12px}
    .hd{margin-bottom:8px;gap:4px 8px} .hd h1{font-size:15px} .hd .stand{font-size:10.5px;width:100%;order:3}
    .pill{font-size:10px;padding:2px 7px}
    .kpis{grid-template-columns:repeat(2,minmax(0,1fr));gap:8px} .tile{padding:9px 11px} .kzv{font-size:17px}
    .kmc{padding:11px 12px} .kg div,.ke div{font-size:11px}
    .cr{grid-template-columns:minmax(0,1fr) 70px;}
    .cr .cb{grid-column:1 / -1;order:3}
  }
</style>
<div class="w">
  <div class="hd">
    <h1>$title · Kältemaschinen$iKm</h1>
    $sw
    <span class="pill $pillAnl">$run von $anzahl in Betrieb</span>
    <span class="stand">Stand $stand</span>
  </div>
  <div class="kpis">$kpis</div>
  <div class="kms">$cards</div>
  $cmpCard
</div>
HTML;
    }

    /** Detail „Kältemaschinen im Vergleich“: Leistung, Verbrauch und Betriebszustand aller Maschinen. */
    private function detailChillers(array &$ctx): array
    {
        $colors = [self::C_BLUE, self::C_VIOLET, self::C_CYAN, self::C_AMBER, self::C_GREEN, self::C_RED];
        $pw = [];
        $en = [];
        $states = [];
        $stats = [];
        $k = 0;
        $tot = 0.0;
        $sums = [];
        foreach ($this->getAggregates() as $i => $a) {
            if ($a['Type'] !== self::TYPE_CHILLER) {
                continue;
            }
            $name = $a['Name'] . ($a['Label'] !== '' ? ' · ' . $a['Label'] : '');
            $col = $colors[$k % count($colors)];
            $pw[] = $this->ser($name, $col, $this->archOwn("A{$i}_Power", $ctx, 'Leistung ' . $a['Name']) ?? $this->arch($a['PowerID'], $ctx, 'Leistung ' . $a['Name'], $this->ReadPropertyFloat('ChillerPowerFactor')));
            $e = $this->arch($a['CounterID'], $ctx, 'Zähler ' . $a['Name'], $this->ReadPropertyFloat('ChillerCounterFactor'), false, true);
            $en[] = $this->ser($name, $col, $e);
            $sums[$name] = $this->pStats($e)['sum'];
            $tot += (float) $sums[$name];
            $states[] = $this->panel('Betriebszustand ' . $name, '', [$this->ser('Zustand', $col, $this->archState((int) @$this->GetIDForIdent("A{$i}_State") ?: $a['VariableID'], $ctx, 'Status ' . $a['Name']))], ['k' => 'state']);
            $k++;
        }
        // Pumpen + Steuerung (EMU)
        $pw[] = $this->ser('Pumpen + Steuerung', self::C_GREEN, $this->archOwn('ElectricPowerAux', $ctx, 'Leistung Pumpen + Steuerung'), ['dash' => 1]);
        $eAux = $this->arch($this->ReadPropertyInteger('EnergyCounterID'), $ctx, 'Zähler EMU', $this->ReadPropertyFloat('EnergyCounterFactor'), false, true);
        $en[] = $this->ser('Pumpen + Steuerung', self::C_GREEN, $eAux);
        $sums['Pumpen + Steuerung'] = $this->pStats($eAux)['sum'];
        $tot += (float) $sums['Pumpen + Steuerung'];
        foreach ($sums as $name => $s) {
            $stats[] = [$name, $s === null ? '–' : $this->v($s / 1000, 2, 'MWh') . ($tot > 0 ? ' · ' . $this->fmt($s / $tot * 100, 0) . ' %' : '')];
        }
        array_unshift($stats, ['Strom gesamt ' . $this->rangeText($ctx['range']), $this->v($tot / 1000, 2, 'MWh')]);
        $per = ['24h' => 'Stunde', '7d' => 'Tag', '30d' => 'Tag', '12m' => 'Monat'][$ctx['range']];
        $panels = array_merge([
            $this->panel('Elektrische Leistung', 'kW', $pw, ['y0' => true]),
            $this->panel("Stromverbrauch je $per", 'kWh', $en, ['k' => 'bar', 'w' => $ctx['bw'], 'dg' => 0, 'stack' => 1]),
        ], $states);
        return ['title' => 'Kältemaschinen und Pumpen im Vergleich', 'sub' => 'Leistung, Stromverbrauch und Laufzeiten – Kältemaschinen (Janitza) und Pumpen + Steuerung (EMU)', 'stats' => $stats, 'panels' => $panels, 'ik' => 'd_chillers'];
    }

    // =====================================================================
    // Kachel mit Detailansichten (HTML-SDK, Symcon ≥ 7.1)
    // =====================================================================

    /** Bereiche der Detailansichten: [Spanne s, Aggregation Linien, Aggregation Balken, Balkenbreite s] */
    private const DETAIL_RANGES = [
        '24h' => [86400, 5, 0, 3600],
        '7d'  => [604800, 0, 1, 86400],
        '30d' => [2592000, 0, 1, 86400],
        '12m' => [31536000, 1, 3, 2629800],
    ];
    private const C_BLUE = '#2f6fe4';
    private const C_GREEN = '#16a34a';
    private const C_ORANGE = '#e8790c';
    private const C_RED = '#e5484d';
    private const C_CYAN = '#06b6d4';
    private const C_AMBER = '#f59e0b';
    private const C_VIOLET = '#8a6dff';
    private const C_GREY = '#9aa3b2';

    /** Kachel der Instanz in der Kachel-Visualisierung (HTML-SDK). */
    public function GetVisualizationTile(): string
    {
        return $this->tileShell($this->ReadPropertyInteger('TileView'));
    }

    /** Kachel-HTML für eine Ansicht (0 = umschaltbar, 1 = Übersicht, 2 = Schema) – auch für das Modul „Kälteanlage Ansicht“. */
    public function GetTileShell(int $View): string
    {
        return $this->tileShell($View);
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'Detail') {
            $this->pushVisu($this->GetDetail((string) $Value));
            return;
        }
        throw new Exception('Ungültiger Ident ' . $Ident);
    }

    /**
     * Daten einer Detailansicht als JSON. $Request = {"k": Schlüssel, "r": Zeitraum, "id": Anfrage-ID}.
     * Schlüssel: agg:<Listenplatz>, cooling, eer, iso, emu, freecool, loop:<n>, act:<n>, pressure, circuit:<1|2>, tanks, messages
     */
    public function GetDetail(string $Request): string
    {
        $this->resetCache();
        $q = json_decode($Request, true);
        $q = is_array($q) ? $q : ['k' => $Request];
        $key = (string) ($q['k'] ?? '');
        $range = (string) ($q['r'] ?? '');
        try {
            $d = $this->detail($key, $range);
        } catch (Throwable $e) {
            $d = ['title' => 'Details', 'err' => $e->getMessage()];
        }
        $d['t'] = 'd';
        $d['id'] = (string) ($q['id'] ?? '');
        $d['k'] = $key;
        return (string) json_encode($d, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);
    }

    private function pushVisu(string $json): void
    {
        if (method_exists($this, 'UpdateVisualizationValue')) {
            @$this->UpdateVisualizationValue($json);
        }
    }

    private function detail(string $key, string $range): array
    {
        [$kind, $arg] = array_pad(explode(':', $key, 2), 2, '');
        $ranges = in_array($kind, ['iso'], true) ? ['30d', '12m'] : ($kind === 'messages' ? [] : ['24h', '7d', '30d', '12m']);
        if (!in_array($range, $ranges, true)) {
            $range = $ranges[0] ?? '';
            if ($kind === 'iso') {
                $range = '12m';
            }
        }
        $r = $range !== '' ? self::DETAIL_RANGES[$range] : [86400, 5, 0, 3600];
        $to = time();
        $ctx = ['from' => $to - $r[0], 'to' => $to, 'lvl' => $r[1], 'blvl' => $r[2], 'bw' => $r[3], 'range' => $range, 'missing' => []];
        $out = match ($kind) {
            'agg'      => $this->detailAggregate((int) $arg, $ctx),
            'chillers' => $this->detailChillers($ctx),
            'cooling'  => $this->detailCooling($ctx),
            'eer'      => $this->detailEER($ctx),
            'iso'      => $this->detailISO($ctx),
            'emu'      => $this->detailEMU($ctx),
            'freecool' => $this->detailFreeCooling($ctx),
            'loop'     => $this->detailLoop((int) $arg, $ctx),
            'act'      => $this->detailActuator((int) $arg, $ctx),
            'pressure' => $this->detailPressure($ctx),
            'circuit'  => $this->detailCircuit((int) $arg, $ctx),
            'tanks'    => $this->detailTanks($ctx),
            'messages' => $this->detailMessages(),
            default    => throw new Exception('Unbekannte Detailansicht: ' . $key),
        };
        // leere Diagramme entfernen
        $out['panels'] = array_values(array_filter(array_map(static function ($p) {
            $p['s'] = array_values(array_filter($p['s'] ?? []));
            return $p;
        }, $out['panels'] ?? []), static fn ($p) => count($p['s']) > 0));
        if (count($ctx['missing'])) {
            $out['note'] = 'Ohne Archivdaten: ' . implode(', ', array_unique($ctx['missing'])) . ' – Archivierung ist ab jetzt aktiv (Einstellung „Quellwerte archivieren“), Verlauf füllt sich.';
        }
        $out['r'] = $range;
        $out['ranges'] = $ranges;
        $out['from'] = $ctx['from'];
        $out['to'] = $ctx['to'];
        return $out;
    }

    // ---------- Archivzugriff ----------

    private function arch(int $vid, array &$ctx, string $name, float $factor = 1.0, bool $rawOnly = false, bool $bars = false): ?array
    {
        $aid = $this->archiveID();
        if ($vid <= 0 || !IPS_VariableExists($vid) || $aid === 0 || !AC_GetLoggingStatus($aid, $vid)) {
            if ($vid > 0) {
                $ctx['missing'][] = $name;
            }
            return null;
        }
        if ($rawOnly && IPS_GetVariable($vid)['VariableType'] !== 1) {
            $factor = 1.0;
        }
        $rows = @AC_GetAggregatedValues($aid, $vid, $bars ? $ctx['blvl'] : $ctx['lvl'], $ctx['from'], $ctx['to'], 0);
        if (!is_array($rows)) {
            return null;
        }
        $out = [];
        foreach ($rows as $row) {
            $out[] = [(int) $row['TimeStamp'], round((float) $row['Avg'] * $factor, 4)];
        }
        usort($out, static fn ($a, $b) => $a[0] <=> $b[0]);
        return $out;
    }

    private function archOwn(string $ident, array &$ctx, string $name, bool $bars = false): ?array
    {
        $vid = @$this->GetIDForIdent($ident);
        return $vid ? $this->arch((int) $vid, $ctx, $name, 1.0, false, $bars) : null;
    }

    /** Zustandsverlauf (0 Aus, 1 Ein, 2 Störung, 3 Sperre) aus den geloggten Rohwerten. */
    private function archState(int $vid, array &$ctx, string $name): ?array
    {
        $aid = $this->archiveID();
        if ($vid <= 0 || !IPS_VariableExists($vid) || $aid === 0 || !AC_GetLoggingStatus($aid, $vid)) {
            $ctx['missing'][] = $name;
            return null;
        }
        $map = function ($raw): int {
            [$on, $fault, $locked] = $this->decodeStatus($raw);
            return $fault ? 2 : ($on ? 1 : ($locked ? 3 : 0));
        };
        $pts = [];
        $prev = @AC_GetLoggedValues($aid, $vid, 0, $ctx['from'] - 1, 1);
        if (is_array($prev) && count($prev)) {
            $pts[] = [$ctx['from'], $map($prev[0]['Value'])];
        }
        $rows = @AC_GetLoggedValues($aid, $vid, $ctx['from'], $ctx['to'], 10000);
        foreach (array_reverse(is_array($rows) ? $rows : []) as $row) {
            $v = $map($row['Value']);
            if (count($pts) === 0 || end($pts)[1] !== $v) {
                $pts[] = [(int) $row['TimeStamp'], $v];
            }
        }
        if (count($pts)) {
            $pts[] = [$ctx['to'], end($pts)[1]];
        }
        return $pts;
    }

    private function ser(string $name, string $color, ?array $pts, array $extra = []): ?array
    {
        return $pts === null ? null : array_merge(['n' => $name, 'c' => $color, 'd' => $pts], $extra);
    }

    private function panel(string $title, string $unit, array $series, array $extra = []): array
    {
        return array_merge(['title' => $title, 'u' => $unit, 'k' => 'line', 'dg' => 1, 's' => $series], $extra);
    }

    private function pStats(?array $pts): array
    {
        $v = array_column($pts ?? [], 1);
        if (count($v) === 0) {
            return ['avg' => null, 'min' => null, 'max' => null, 'sum' => null];
        }
        return ['avg' => array_sum($v) / count($v), 'min' => min($v), 'max' => max($v), 'sum' => array_sum($v)];
    }

    private function onShare(?array $state, int $from, int $to): ?float
    {
        if (!$state || count($state) < 2) {
            return null;
        }
        $on = 0;
        for ($k = 0; $k < count($state) - 1; $k++) {
            if ($state[$k][1] === 1) {
                $on += max(0, min($to, $state[$k + 1][0]) - max($from, $state[$k][0]));
            }
        }
        return $to > $from ? $on / ($to - $from) * 100 : null;
    }

    private function v(?float $v, int $dg, string $unit = ''): string
    {
        return $v === null ? '–' : $this->fmt($v, $dg) . ($unit !== '' ? ' ' . $unit : '');
    }

    private function rangeText(string $r): string
    {
        return ['24h' => '24 h', '7d' => '7 Tage', '30d' => '30 Tage', '12m' => '12 Monate'][$r] ?? '';
    }

    // ---------- Detailansichten ----------

    private function detailAggregate(int $i, array &$ctx): array
    {
        $aggs = $this->getAggregates();
        if (!isset($aggs[$i])) {
            throw new Exception('Aggregat nicht gefunden');
        }
        $a = $aggs[$i];
        $typeText = [self::TYPE_CHILLER => 'Kältemaschine', self::TYPE_PUMP => 'Pumpe', self::TYPE_FAN => 'Freikühler-Lüfter', self::TYPE_OTHER => 'Aggregat'][$a['Type']] ?? 'Aggregat';
        $stateVid = (int) @$this->GetIDForIdent("A{$i}_State");
        $state = $this->archState($stateVid ?: $a['VariableID'], $ctx, 'Status');
        $cur = $this->hasIdent("A{$i}_State") ? (int) $this->GetValue("A{$i}_State") : null;
        [$on, $fault, $locked] = $cur !== null ? $this->decodeStatus($cur) : [false, false, false];
        $stTxt = $cur === null ? '–' : ($fault ? 'Störung' : ($on ? 'in Betrieb' : ($locked ? 'gesperrt' : 'aus')));
        $share = $this->onShare($state, $ctx['from'], $ctx['to']);
        $stats = [['Status', $stTxt, $fault ? 'krit' : ($on ? 'ok' : '')]];
        $panels = [];
        if ($a['Type'] === self::TYPE_CHILLER) {
            $pw = $this->archOwn("A{$i}_Power", $ctx, 'Leistung') ?? $this->arch($a['PowerID'], $ctx, 'Leistung', $this->ReadPropertyFloat('ChillerPowerFactor'));
            $panels[] = $this->panel('Elektrische Leistung', 'kW', [$this->ser('Leistung', self::C_BLUE, $pw, ['f' => 1])], ['y0' => true]);
            $temps = [];
            if ($a['SetpointID'] > 0) {
                $temps[] = $this->ser('Sollwert', self::C_ORANGE, $this->arch($a['SetpointID'], $ctx, 'Sollwert', $this->ReadPropertyFloat('ChillerSetpointFactor'), true), ['dash' => 1]);
            }
            $temps[] = $this->ser('Vorlauf Kreis 1', self::C_BLUE, $this->arch($this->ReadPropertyInteger('SupplyTempID'), $ctx, 'Vorlauf Kreis 1'));
            $temps[] = $this->ser('Vorlauf Kreis 2', self::C_CYAN, $this->arch($this->ReadPropertyInteger('SupplyTemp2ID'), $ctx, 'Vorlauf Kreis 2'));
            $panels[] = $this->panel('Sollwert und Vorlauf Werkzeugkühlung', '°C', $temps);
            $energy = $this->arch($a['CounterID'], $ctx, 'Zähler', $this->ReadPropertyFloat('ChillerCounterFactor'), false, true);
            if ($energy !== null) {
                $panels[] = $this->panel('Stromverbrauch je ' . ['24h' => 'Stunde', '7d' => 'Tag', '30d' => 'Tag', '12m' => 'Monat'][$ctx['range']], 'kWh', [$this->ser('Verbrauch', self::C_VIOLET, $energy)], ['k' => 'bar', 'w' => $ctx['bw'], 'dg' => 0]);
            }
            $ps = $this->pStats(array_values(array_filter($pw ?? [], fn ($p) => $p[1] >= $this->ReadPropertyFloat('MinChillerPower'))));
            $stats[] = ['Leistung aktuell', $this->v($this->hasIdent("A{$i}_Power") ? (float) $this->GetValue("A{$i}_Power") : null, 1, 'kW')];
            if ($this->hasIdent("A{$i}_Setpoint")) {
                $stats[] = ['Sollwert', $this->v((float) $this->GetValue("A{$i}_Setpoint"), 1, '°C')];
            }
            $stats[] = ['Ø Leistung im Betrieb', $this->v($ps['avg'], 1, 'kW')];
            $stats[] = ['Max. Leistung', $this->v($this->pStats($pw)['max'], 1, 'kW')];
            if ($energy !== null) {
                $stats[] = ['Strom ' . $this->rangeText($ctx['range']), $this->v($this->pStats($energy)['sum'] / 1000, 2, 'MWh')];
            }
        } else {
            if ($a['PowerID'] > 0) {
                $panels[] = $this->panel('Leistung', 'kW', [$this->ser('Leistung', self::C_BLUE, $this->archOwn("A{$i}_Power", $ctx, 'Leistung'))], ['y0' => true]);
            }
        }
        array_unshift($panels, $this->panel('Betriebszustand', '', [$this->ser('Zustand', self::C_GREEN, $state)], ['k' => 'state']));
        $stats[] = ['Einschaltdauer ' . $this->rangeText($ctx['range']), $this->v($share, 0, '%')];
        foreach ([["A{$i}_HoursToday", 'Laufzeit heute', 'h', 1], ["A{$i}_Hours", 'Betriebsstunden', 'h', 0], ["A{$i}_StartsToday", 'Starts heute', '', 0], ["A{$i}_StartsTotal", 'Starts gesamt', '', 0]] as [$id, $lbl, $u, $dg]) {
            if ($this->hasIdent($id)) {
                $stats[] = [$lbl, $this->v((float) $this->GetValue($id), $dg, $u)];
            }
        }
        return ['title' => $a['Name'] . ($a['Label'] !== '' ? ' · ' . $a['Label'] : ''), 'sub' => $typeText, 'stats' => $stats, 'panels' => $panels,
            'ik' => [self::TYPE_CHILLER => 'd_chiller', self::TYPE_PUMP => 'd_pump', self::TYPE_FAN => 'd_fan'][$a['Type']] ?? 'd_agg'];
    }

    private function detailCooling(array &$ctx): array
    {
        $tot = $this->archOwn('CoolingPower', $ctx, 'Kälteleistung');
        $nL = $this->ReadPropertyString('RingLeftName');
        $nR = $this->ReadPropertyString('RingRightName');
        $panels = [
            $this->panel('Kälteleistung', 'kW', [
                $this->ser('gesamt', self::C_BLUE, $tot),
                $this->ser($nL, self::C_CYAN, $this->arch($this->ReadPropertyInteger('CoolingLeftID'), $ctx, $nL)),
                $this->ser($nR, self::C_VIOLET, $this->arch($this->ReadPropertyInteger('CoolingRightID'), $ctx, $nR)),
            ], ['y0' => true, 'dg' => 0]),
            $this->panel('Durchfluss', 'm³/h', [
                $this->ser($nL, self::C_CYAN, $this->arch($this->ReadPropertyInteger('FlowLeftID'), $ctx, 'Durchfluss links')),
                $this->ser($nR, self::C_VIOLET, $this->arch($this->ReadPropertyInteger('FlowRightID'), $ctx, 'Durchfluss rechts')),
            ]),
            $this->panel('Spreizung ΔT', 'K', [
                $this->ser($nL, self::C_CYAN, $this->arch($this->ReadPropertyInteger('DeltaTLeftID'), $ctx, 'ΔT links')),
                $this->ser($nR, self::C_VIOLET, $this->arch($this->ReadPropertyInteger('DeltaTRightID'), $ctx, 'ΔT rechts')),
            ], ['dg' => 2]),
        ];
        $s = $this->pStats($tot);
        $hours = ($ctx['to'] - $ctx['from']) / 3600;
        return ['title' => 'Kälteleistung', 'sub' => 'Werkzeugkühlung · Kreis 1 und 2', 'panels' => $panels, 'stats' => [
            ['aktuell', $this->v((float) $this->GetValue('CoolingPower'), 0, 'kW')],
            ['Ø ' . $this->rangeText($ctx['range']), $this->v($s['avg'], 0, 'kW')],
            ['Maximum', $this->v($s['max'], 0, 'kW')],
            ['Kälteenergie', $this->v($s['avg'] !== null ? $s['avg'] * $hours / 1000 : null, 1, 'MWh')],
            ['Kälte heute', $this->v((float) $this->GetValue('CoolToday') / 1000, 2, 'MWh')],
        ]];
    }

    /** Tageswerte aus der Historie (inkl. laufendem Tag), optional zu Monaten zusammengefasst. */
    private function historySeries(array $ctx, bool $monthly): array
    {
        $rows = $this->loadHistory();
        $today = json_decode($this->ReadAttributeString('Today'), true);
        if (is_array($today) && isset($today['d'])) {
            $rows[] = $this->dayRecord($today, $this->readScaled('EnergyCounterID', 'EnergyCounterFactor'), time(), false);
        }
        $from = date('Y-m-d', $ctx['from']);
        $agg = [];
        foreach ($rows as $r) {
            if ($r['d'] < $from) {
                continue;
            }
            $k = $monthly ? substr($r['d'], 0, 7) . '-01' : $r['d'];
            $a = $agg[$k] ?? ['el' => 0.0, 'ela' => 0.0, 'eln' => 0.0, 'th' => 0.0, 'cdd' => 0.0, 'n' => 0, 'hasA' => false];
            $a['el'] += (float) ($r['el'] ?? 0);
            $a['ela'] += (float) ($r['ela'] ?? 0);
            $a['eln'] += (float) ($r['eln'] ?? 0);
            $a['th'] += (float) ($r['th'] ?? 0);
            $a['cdd'] += (float) ($r['cdd'] ?? 0);
            $a['hasA'] = $a['hasA'] || ($r['ela'] ?? null) !== null;
            $a['n']++;
            $agg[$k] = $a;
        }
        ksort($agg);
        return $agg;
    }

    private function detailEER(array &$ctx): array
    {
        $panels = [];
        if (in_array($ctx['range'], ['24h', '7d'], true)) {
            $panels[] = $this->panel('EER (gleitend 15 min)', '', [
                $this->ser('EER Erzeugung', self::C_GREEN, $this->archOwn('EERGen15', $ctx, 'EER Erzeugung')),
                $this->ser('System-EER', self::C_ORANGE, $this->archOwn('EERSys15', $ctx, 'System-EER')),
            ], ['dg' => 2, 'ref' => [['v' => $this->ReadPropertyFloat('SysThresholdOk'), 'n' => 'Ziel System-EER', 'c' => self::C_ORANGE]]]);
            $panels[] = $this->panel('Leistung', 'kW', [
                $this->ser('Kälte', self::C_BLUE, $this->archOwn('CoolingPower', $ctx, 'Kälteleistung')),
                $this->ser('Strom gesamt', self::C_RED, $this->archOwn('ElectricPower', $ctx, 'Strom gesamt')),
                $this->ser('Strom Kältemaschinen', self::C_VIOLET, $this->archOwn('ElectricPowerGen', $ctx, 'Strom Kältemaschinen')),
            ], ['y0' => true, 'dg' => 0]);
        } else {
            $monthly = $ctx['range'] === '12m';
            $h = $this->historySeries($ctx, $monthly);
            $gen = $sys = $el = $th = [];
            foreach ($h as $d => $a) {
                $ts = strtotime($d);
                $gen[] = [$ts, $a['hasA'] && $a['ela'] > 0 ? round($a['th'] / $a['ela'], 2) : null];
                $sys[] = [$ts, $a['el'] > 0 ? round($a['th'] / $a['el'], 2) : null];
                $el[] = [$ts, round($a['el'] / 1000, 2)];
                $th[] = [$ts, round($a['th'] / 1000, 2)];
            }
            $w = $monthly ? 2629800 : 86400;
            $panels[] = $this->panel('EER je ' . ($monthly ? 'Monat' : 'Tag'), '', [$this->ser('EER Erzeugung', self::C_GREEN, $gen), $this->ser('System-EER', self::C_ORANGE, $sys)], ['k' => 'bar', 'w' => $w, 'dg' => 2]);
            $panels[] = $this->panel('Energie je ' . ($monthly ? 'Monat' : 'Tag'), 'MWh', [$this->ser('Kälte', self::C_BLUE, $th), $this->ser('Strom', self::C_RED, $el)], ['k' => 'bar', 'w' => $w, 'dg' => 1]);
        }
        return ['title' => 'Effizienz (EER)', 'sub' => 'EER Erzeugung = Kälte / Strom Kältemaschinen · System-EER inkl. Pumpen + Steuerung', 'panels' => $panels, 'stats' => [
            ['EER Erzeugung aktuell', $this->v((float) $this->GetValue('EERGen'), 2)],
            ['System-EER aktuell', $this->v((float) $this->GetValue('EER'), 2)],
            ['EER Erzeugung Monat', $this->v((float) $this->GetValue('EERGenMonth'), 2)],
            ['System-EER Monat', $this->v((float) $this->GetValue('EERMonth'), 2)],
            ['System-EER 12 Monate', $this->v((float) $this->GetValue('EERSys12M'), 2)],
            ['Anteil Pumpen Monat', $this->v((float) $this->GetValue('AuxShareMonth'), 1, '%')],
        ]];
    }

    private function detailISO(array &$ctx): array
    {
        $monthly = $ctx['range'] === '12m';
        $h = $this->historySeries($ctx, $monthly);
        [$ba, $bb, $bc, $active] = $this->baseline();
        $ela = $eln = $th = $sec = $exp = $cus = [];
        $cum = 0.0;
        foreach ($h as $d => $a) {
            $ts = strtotime($d);
            $ela[] = [$ts, round($a['ela'] / 1000, 2)];
            $eln[] = [$ts, round($a['eln'] / 1000, 2)];
            $th[] = [$ts, round($a['th'] / 1000, 2)];
            $sec[] = [$ts, $a['th'] > 0 ? round($a['el'] / $a['th'] * 1000, 1) : null];
            if ($active && $a['th'] > 0) {
                $e = $ba * $a['n'] + $bb * $a['th'] + $bc * $a['cdd'];
                $exp[] = [$ts, round($e / $a['th'] * 1000, 1)];
                $cum += $a['el'] - $e;
                $cus[] = [$ts, round($cum / 1000, 2)];
            }
        }
        $w = $monthly ? 2629800 : 86400;
        $per = $monthly ? 'Monat' : 'Tag';
        $panels = [
            $this->panel("Strom je $per", 'MWh', [$this->ser('Kältemaschinen', self::C_VIOLET, $ela), $this->ser('Pumpen + Steuerung', self::C_BLUE, $eln)], ['k' => 'bar', 'w' => $w, 'stack' => 1]),
            $this->panel("Kälteenergie je $per", 'MWh', [$this->ser('Kälte', self::C_CYAN, $th)], ['k' => 'bar', 'w' => $w]),
            $this->panel('Spezifischer Strom (EnPI)', 'kWh/MWh', [$this->ser('Ist', self::C_RED, $sec), $active ? $this->ser('Baseline', self::C_GREY, $exp, ['dash' => 1]) : null], ['dg' => 0]),
        ];
        if ($active) {
            $panels[] = $this->panel('CUSUM (Ist − Baseline, kumuliert)', 'MWh', [$this->ser('CUSUM', self::C_ORANGE, $cus)], ['dg' => 2, 'ref' => [['v' => 0, 'n' => '', 'c' => self::C_GREY]]]);
        }
        $m = (float) $this->GetValue('SECMonth');
        $stats = [
            ['kWh/MWh Monat', $this->v($m, 0)],
            ['Baseline-Abweichung Monat', $active ? $this->v((float) $this->GetValue('BaselineDeviationMonth'), 1, '%') : 'keine Baseline'],
            ['CUSUM', $active ? $this->v((float) $this->GetValue('CUSUM') / 1000, 2, 'MWh') : '–'],
            ['Baseline', $active ? sprintf('a %s · b %s · c %s', $this->fmt($ba, 0), $this->fmt($bb, 3), $this->fmt($bc, 1)) : '–'],
            ['R² / Tage', $active ? $this->fmt($this->ReadPropertyFloat('BaselineR2'), 3) . ' / ' . $this->ReadPropertyInteger('BaselineN') : '–'],
            ['Freikühlung Monat', $this->v((float) $this->GetValue('FreeCoolShareMonth'), 1, '%')],
        ];
        return ['title' => 'ISO 50001 – Energieleistung', 'sub' => 'Baseline ' . $this->ReadPropertyString('BaselineFrom') . ' bis ' . $this->ReadPropertyString('BaselineTo') . ' · E = a + b·Kälte + c·Kühlgradtage', 'panels' => $panels, 'stats' => $stats];
    }

    private function detailEMU(array &$ctx): array
    {
        $panels = [
            $this->panel('Wirkleistung Pumpen + Steuerung', 'kW', [$this->ser('Wirkleistung', self::C_BLUE, $this->archOwn('ElectricPowerAux', $ctx, 'Wirkleistung'))], ['y0' => true]),
            $this->panel('Pumpen und Lüfter in Betrieb', 'Anzahl', [
                $this->ser('Pumpen', self::C_GREEN, $this->archOwn('PumpsRunning', $ctx, 'Pumpen in Betrieb')),
                $this->ser('Lüfter', self::C_CYAN, $this->archOwn('FansRunning', $ctx, 'Lüfter in Betrieb')),
            ], ['y0' => true, 'dg' => 0]),
            $this->panel('Netzqualität', '', [
                $this->ser('cos φ', self::C_VIOLET, $this->archOwn('PowerFactorAvg', $ctx, 'cos φ')),
            ], ['dg' => 3]),
            $this->panel('Unsymmetrie', '%', [
                $this->ser('Spannung', self::C_ORANGE, $this->archOwn('VoltageImbalance', $ctx, 'Spannungsunsymmetrie')),
                $this->ser('Strom', self::C_RED, $this->archOwn('CurrentImbalance', $ctx, 'Stromunsymmetrie')),
            ], ['dg' => 1]),
        ];
        $s = $this->pStats($panels[0]['s'][0]['d'] ?? null);
        $stats = [
            ['Wirkleistung aktuell', $this->v((float) $this->GetValue('ElectricPowerAux'), 1, 'kW')],
            ['Ø ' . $this->rangeText($ctx['range']), $this->v($s['avg'], 1, 'kW')],
            ['Maximum', $this->v($s['max'], 1, 'kW')],
            ['Pumpen in Betrieb', $this->v((float) $this->GetValue('PumpsRunning'), 0)],
            ['cos φ', $this->v((float) $this->GetValue('PowerFactorAvg'), 3)],
            ['Anteil am Strom Monat', $this->v((float) $this->GetValue('AuxShareMonth'), 1, '%')],
        ];
        foreach (['VoltageL1ID' => 'U L1', 'VoltageL2ID' => 'U L2', 'VoltageL3ID' => 'U L3'] as $p => $lbl) {
            $stats[] = [$lbl, $this->v($this->read($p), 1, 'V')];
        }
        return ['title' => 'Pumpen + Steuerung (EMU)', 'sub' => 'Nebenverbraucher der Kälteanlage', 'panels' => $panels, 'stats' => $stats];
    }

    private function detailFreeCooling(array &$ctx): array
    {
        $rl = [];
        $colors = [self::C_CYAN, self::C_VIOLET, self::C_BLUE];
        $k = 0;
        foreach ($this->getLoops() as $i => $l) {
            if (stripos($l['Name'], 'Freikühler') === false || !$this->hasIdent("LOOP{$i}_Setpoint")) {
                continue;
            }
            $rl[] = $this->ser($l['Name'], $colors[$k % 3], $this->arch($l['ActualID'], $ctx, $l['Name']));
            $rl[] = $this->ser('Soll ' . $l['Name'], $colors[$k % 3], $this->archOwn("LOOP{$i}_Setpoint", $ctx, 'Sollwert ' . $l['Name']), ['dash' => 1]);
            $k++;
        }
        $panels = [
            $this->panel('Lüfter in Betrieb', 'Anzahl', [
                $this->ser('Freikühler PCD21', self::C_CYAN, $this->arch($this->ReadPropertyInteger('FreeCoolerFans1ID'), $ctx, 'Lüfter PCD21')),
                $this->ser('Freikühler PCD22', self::C_VIOLET, $this->arch($this->ReadPropertyInteger('FreeCoolerFans2ID'), $ctx, 'Lüfter PCD22')),
            ], ['y0' => true, 'dg' => 0]),
            $this->panel('Rücklauf Freikühler', '°C', $rl),
            $this->panel('Außentemperatur', '°C', [$this->ser('außen', self::C_AMBER, $this->arch($this->ReadPropertyInteger('OutdoorTempID'), $ctx, 'Außentemperatur'))],
                ['ref' => [['v' => $this->ReadPropertyFloat('CDDBase'), 'n' => 'Basis Kühlgradtage', 'c' => self::C_GREY]]]),
        ];
        return ['title' => 'Freikühler', 'sub' => 'Lüfter, Rücklauf und Außentemperatur', 'panels' => $panels, 'stats' => [
            ['Lüfter in Betrieb', $this->v((float) $this->GetValue('FansRunning'), 0)],
            ['Außentemperatur', $this->v($this->read('OutdoorTempID'), 1, '°C')],
            ['Lüfterlaufzeit heute', $this->v((float) $this->GetValue('FanHoursToday'), 1, 'h')],
            ['Freikühlung Monat', $this->v((float) $this->GetValue('FreeCoolShareMonth'), 1, '%')],
            ['Freikühlbetrieb Monat', $this->v((float) $this->GetValue('FreeCoolHoursMonth'), 0, 'h')],
            ['Lüfter je MWh Kälte', $this->v((float) $this->GetValue('FanHoursPerMWhMonth'), 2, 'h/MWh')],
        ]];
    }

    private function detailLoop(int $i, array &$ctx): array
    {
        $loops = $this->getLoops();
        if (!isset($loops[$i]) || !$this->hasIdent("LOOP{$i}_Setpoint")) {
            throw new Exception('Regelkreis nicht gefunden');
        }
        $l = $loops[$i];
        $dev = $this->archOwn("LOOP{$i}_Deviation", $ctx, 'Abweichung');
        $tol = $l['Tolerance'];
        $panels = [
            $this->panel('Ist und Soll', '°C', [
                $this->ser('Ist', self::C_BLUE, $this->arch($l['ActualID'], $ctx, 'Istwert')),
                $this->ser('Soll', self::C_ORANGE, $this->archOwn("LOOP{$i}_Setpoint", $ctx, 'Sollwert'), ['dash' => 1]),
            ]),
            $this->panel('Regelabweichung', 'K', [$this->ser('Abweichung', self::C_VIOLET, $dev)],
                ['ref' => $tol > 0 ? [['v' => $tol, 'n' => '+Toleranz', 'c' => self::C_ORANGE], ['v' => -$tol, 'n' => '−Toleranz', 'c' => self::C_ORANGE], ['v' => 0, 'n' => '', 'c' => self::C_GREY]] : [['v' => 0, 'n' => '', 'c' => self::C_GREY]]]),
        ];
        $vals = array_column($dev ?? [], 1);
        $abs = array_map('abs', $vals);
        $out = $tol > 0 && count($vals) ? count(array_filter($abs, static fn ($x) => $x > $tol)) / count($vals) * 100 : null;
        return ['title' => $l['Name'], 'sub' => 'Regelkreis · Toleranz ±' . $this->fmt($tol, 1) . ' K, Meldung nach ' . $l['Minutes'] . ' min', 'panels' => $panels, 'stats' => [
            ['Istwert', $this->v($this->readID($l['ActualID']), 1, '°C')],
            ['Sollwert', $this->v((float) $this->GetValue("LOOP{$i}_Setpoint"), 1, '°C')],
            ['Abweichung', $this->v((float) $this->GetValue("LOOP{$i}_Deviation"), 1, 'K')],
            ['Ø |Abweichung|', $this->v(count($abs) ? array_sum($abs) / count($abs) : null, 2, 'K')],
            ['Max. |Abweichung|', $this->v(count($abs) ? max($abs) : null, 2, 'K')],
            ['außerhalb Toleranz', $this->v($out, 0, '%')],
        ]];
    }

    private function detailActuator(int $i, array &$ctx): array
    {
        $acts = $this->getActuators();
        if (!isset($acts[$i]) || !$this->hasIdent("ACT{$i}_Value")) {
            throw new Exception('Stellglied nicht gefunden');
        }
        $a = $acts[$i];
        $pts = $this->archOwn("ACT{$i}_Value", $ctx, 'Stellwert');
        $vals = array_column($pts ?? [], 1);
        $sat = $a['Threshold'] > 0 && count($vals) ? count(array_filter($vals, static fn ($x) => $x >= $a['Threshold'])) / count($vals) * 100 : null;
        $panels = [$this->panel('Stellwert', '%', [$this->ser('Stellwert', self::C_BLUE, $pts)],
            ['y0' => true, 'ymax' => 100, 'ref' => $a['Threshold'] > 0 ? [['v' => $a['Threshold'], 'n' => 'Anschlag', 'c' => self::C_ORANGE]] : []])];
        if (stripos($a['Name'], 'Druck') !== false) {
            $panels[] = $this->pressurePanel($ctx);
        }
        $s = $this->pStats($pts);
        return ['title' => $a['Name'], 'sub' => 'Stellglied · Meldung nach ' . $a['Minutes'] . ' min ab ' . $this->fmt($a['Threshold'], 1) . ' %', 'panels' => $panels, 'stats' => [
            ['aktuell', $this->v((float) $this->GetValue("ACT{$i}_Value"), 1, '%')],
            ['Ø ' . $this->rangeText($ctx['range']), $this->v($s['avg'], 1, '%')],
            ['Minimum', $this->v($s['min'], 1, '%')],
            ['Maximum', $this->v($s['max'], 1, '%')],
            ['Zeit am Anschlag', $this->v($sat, 0, '%')],
        ]];
    }

    private function pressurePanel(array &$ctx): array
    {
        return $this->panel('Druck Werkzeugkühlung', 'bar', [
            $this->ser('Druck', self::C_GREEN, $this->arch($this->ReadPropertyInteger('SupplyPressureID'), $ctx, 'Druck')),
            $this->ser('Sollwert', self::C_ORANGE, $this->arch($this->ReadPropertyInteger('PressureSetpointID'), $ctx, 'Sollwert Druck', $this->ReadPropertyFloat('PressureSetpointFactor'), true), ['dash' => 1]),
        ], ['dg' => 2]);
    }

    private function detailPressure(array &$ctx): array
    {
        $panels = [$this->pressurePanel($ctx)];
        $actKey = null;
        foreach ($this->getActuators() as $i => $a) {
            if (stripos($a['Name'], 'Druck') !== false && $this->hasIdent("ACT{$i}_Value")) {
                $panels[] = $this->panel('Stellwert Frequenzumrichter (Druckregler)', '%', [$this->ser('Stellwert', self::C_BLUE, $this->archOwn("ACT{$i}_Value", $ctx, 'Stellwert'))], ['y0' => true, 'ymax' => 100]);
                $actKey = $i;
                break;
            }
        }
        $wk = [];
        $colors = [self::C_GREEN, self::C_CYAN, self::C_VIOLET];
        foreach ($this->getAggregates() as $i => $a) {
            if ($a['Type'] === self::TYPE_PUMP && preg_match('/PCC3\d/', $a['Name']) && count($wk) < 3) {
                $wk[] = $this->panel('Pumpe ' . (preg_match('/\b(P\d{3}|PCC\d{2}[-_.]?\w*)/', $a['Name'], $m) ? $m[1] : $a['Name']), '', [$this->ser('Zustand', $colors[count($wk)], $this->archState((int) @$this->GetIDForIdent("A{$i}_State"), $ctx, $a['Name']))], ['k' => 'state']);
            }
        }
        $panels = array_merge($panels, $wk);
        $sp = $this->read('PressureSetpointID');
        return ['title' => 'Werkzeugkühlung · Druck und Pumpen', 'sub' => 'Pumpen mit Frequenzumrichter, gemeinsamer Stellwert des Druckreglers', 'panels' => $panels, 'stats' => [
            ['Druck', $this->v($this->read('SupplyPressureID'), 2, 'bar')],
            ['Sollwert', $this->v($sp !== null ? $this->scaleRaw($this->ReadPropertyInteger('PressureSetpointID'), $sp, $this->ReadPropertyFloat('PressureSetpointFactor')) : null, 2, 'bar')],
            ['Abweichung', $this->v((float) $this->GetValue('PressureDeviation'), 2, 'bar')],
            ['Stellwert FU', $actKey !== null ? $this->v((float) $this->GetValue("ACT{$actKey}_Value"), 1, '%') : '–'],
        ]];
    }

    private function detailCircuit(int $n, array &$ctx): array
    {
        $n = $n === 2 ? 2 : 1;
        [$vlP, $rlP, $flP, $qP] = $n === 1 ? ['SupplyTempID', 'ReturnTempID', 'FlowLeftID', 'CoolingLeftID'] : ['SupplyTemp2ID', 'ReturnTemp2ID', 'FlowRightID', 'CoolingRightID'];
        $temps = [
            $this->ser('Vorlauf', self::C_BLUE, $this->arch($this->ReadPropertyInteger($vlP), $ctx, 'Vorlauf')),
            $this->ser('Rücklauf', self::C_RED, $this->arch($this->ReadPropertyInteger($rlP), $ctx, 'Rücklauf')),
        ];
        foreach ($this->getLoops() as $i => $l) {
            if (stripos($l['Name'], 'Kreis ' . $n) !== false && $this->hasIdent("LOOP{$i}_Setpoint")) {
                $temps[] = $this->ser('Sollwert Vorlauf', self::C_ORANGE, $this->archOwn("LOOP{$i}_Setpoint", $ctx, 'Sollwert'), ['dash' => 1]);
                break;
            }
        }
        $q = $this->arch($this->ReadPropertyInteger($qP), $ctx, 'Kälteleistung');
        $panels = [
            $this->panel('Temperaturen', '°C', $temps),
            $this->panel('Kälteleistung', 'kW', [$this->ser('Kälteleistung', self::C_CYAN, $q)], ['y0' => true, 'dg' => 0]),
            $this->panel('Durchfluss', 'm³/h', [$this->ser('Durchfluss', self::C_VIOLET, $this->arch($this->ReadPropertyInteger($flP), $ctx, 'Durchfluss'))]),
        ];
        $vl = $this->read($vlP);
        $rl = $this->read($rlP);
        $s = $this->pStats($q);
        return ['title' => $n === 1 ? 'Kreis 1 · ' . $this->ReadPropertyString('RingLeftName') : 'Kreis 2 · ' . $this->ReadPropertyString('RingRightName'), 'sub' => 'Verbraucher Werkzeugkühlung', 'panels' => $panels, 'stats' => [
            ['Vorlauf', $this->v($vl, 1, '°C')],
            ['Rücklauf', $this->v($rl, 1, '°C')],
            ['Spreizung', $this->v($vl !== null && $rl !== null ? $rl - $vl : null, 2, 'K')],
            ['Durchfluss', $this->v($this->read($flP), 1, 'm³/h')],
            ['Kälteleistung', $this->v($this->read($qP), 0, 'kW')],
            ['Ø ' . $this->rangeText($ctx['range']), $this->v($s['avg'], 0, 'kW')],
        ]];
    }

    private function detailTanks(array &$ctx): array
    {
        $lv = [];
        $stats = [];
        $colors = [self::C_BLUE, self::C_CYAN, self::C_VIOLET, self::C_GREEN, self::C_AMBER];
        foreach ($this->getLimits() as $l) {
            if (stripos($l['Name'], 'Tank') === false) {
                continue;
            }
            $lv[] = $this->ser($l['Name'], $colors[count($lv) % 5], $this->arch($l['VariableID'], $ctx, $l['Name']));
            $stats[] = [$l['Name'], $this->v($this->readID($l['VariableID']), 0, 'cm') . ($l['Min'] > 0 || $l['Max'] > 0 ? ' (' . $this->fmt($l['Min'], 0) . '–' . $this->fmt($l['Max'], 0) . ')' : '')];
        }
        $lv[] = $this->ser('Tank WRG PCD21', self::C_AMBER, $this->arch($this->ReadPropertyInteger('TankLevelID'), $ctx, 'Tank WRG'));
        $stats[] = ['Tank WRG PCD21', $this->v($this->read('TankLevelID'), 0, 'cm') . ' (' . $this->fmt($this->ReadPropertyFloat('TankLevelMin'), 0) . '–' . $this->fmt($this->ReadPropertyFloat('TankLevelMax'), 0) . ')'];
        $temps = [$this->ser('Tank WRG', self::C_AMBER, $this->arch($this->ReadPropertyInteger('TankTempID'), $ctx, 'Temperatur Tank WRG'))];
        foreach ($this->getLoops() as $i => $l) {
            if (stripos($l['Name'], 'Kondensation') !== false && $this->hasIdent("LOOP{$i}_Setpoint")) {
                $temps[] = $this->ser('Tank Kondensation', self::C_RED, $this->arch($l['ActualID'], $ctx, 'Tank Kondensation'));
            }
        }
        $stats[] = ['Temperatur Tank WRG', $this->v($this->read('TankTempID'), 1, '°C')];
        return ['title' => 'Tanks', 'sub' => 'Füllstände (cm) mit Grenzwerten und Temperaturen', 'stats' => $stats, 'panels' => [
            $this->panel('Füllstände', 'cm', $lv, ['dg' => 0]),
            $this->panel('Temperaturen', '°C', $temps),
        ]];
    }

    private function detailMessages(): array
    {
        $log = json_decode($this->ReadAttributeString('MsgLog'), true) ?: [];
        $rows = [];
        foreach (array_reverse($log) as $m) {
            $rows[] = [date('d.m.Y H:i', (int) $m[0]), self::LEVEL_TEXT[(int) $m[1]] ?? '', $m[3] === 1 ? 'kommt' : 'geht', $m[2], isset($m[4]) ? $this->durText((int) $m[4]) : '', (int) $m[1]];
        }
        $active = [];
        foreach (json_decode($this->ReadAttributeString('LogActive'), true) ?: [] as $a) {
            $active[] = [self::LEVEL_TEXT[(int) $a[0]] ?? '', $a[1], 'seit ' . date('d.m. H:i', (int) $a[2])];
        }
        return ['title' => 'Meldungsverlauf', 'sub' => 'Kommende und gehende Meldungen (letzte 300)', 'panels' => [],
            'stats' => [['aktive Meldungen', (string) count($active)], ['Einträge', (string) count($rows)]],
            'active' => $active,
            'table' => ['head' => ['Zeit', 'Stufe', 'Ereignis', 'Meldung', 'Dauer'], 'rows' => $rows]];
    }

    private function durText(int $s): string
    {
        if ($s < 3600) {
            return max(1, (int) round($s / 60)) . ' min';
        }
        if ($s < 86400) {
            return $this->fmt($s / 3600, 1) . ' h';
        }
        return $this->fmt($s / 86400, 1) . ' d';
    }

    /** Meldungsverlauf: Kommen/Gehen aller bestätigten Meldungen (Hinweis, Warnung, Störung). */
    private function logIssues(array $confirmed, int $now): void
    {
        $active = json_decode($this->ReadAttributeString('LogActive'), true) ?: [];
        $log = null;
        foreach ($confirmed as $key => $issue) {
            if (!isset($active[$key])) {
                $active[$key] = [$issue[0], $issue[1], $now];
                $log = $log ?? (json_decode($this->ReadAttributeString('MsgLog'), true) ?: []);
                $log[] = [$now, $issue[0], $issue[1], 1];
            }
        }
        foreach ($active as $key => $a) {
            if (!isset($confirmed[$key])) {
                $log = $log ?? (json_decode($this->ReadAttributeString('MsgLog'), true) ?: []);
                $log[] = [$now, $a[0], $a[1], 0, $now - (int) $a[2]];
                unset($active[$key]);
            }
        }
        if ($log !== null) {
            $this->WriteAttributeString('MsgLog', json_encode(array_slice($log, -300), JSON_UNESCAPED_UNICODE));
        }
        $this->writeAttrIfChanged('LogActive', json_encode($active, JSON_UNESCAPED_UNICODE));
    }

    /** Quellvariablen archivieren, die für die Detaildiagramme gebraucht werden (nur wenn noch nicht archiviert). */
    private function sourceLogList(): array
    {
        $ids = [];
        foreach (['OutdoorTempID', 'CoolingTotalID', 'CoolingLeftID', 'CoolingRightID', 'FlowLeftID', 'FlowRightID', 'DeltaTLeftID', 'DeltaTRightID',
            'SupplyTempID', 'ReturnTempID', 'SupplyTemp2ID', 'ReturnTemp2ID', 'SupplyPressureID', 'PressureSetpointID', 'TankLevelID', 'TankTempID',
            'FreeCoolerFans1ID', 'FreeCoolerFans2ID'] as $p) {
            $ids[$this->ReadPropertyInteger($p)] = 0;
        }
        $ids[$this->ReadPropertyInteger('EnergyCounterID')] = 1;
        foreach ($this->getAggregates() as $a) {
            if ($a['Type'] === self::TYPE_CHILLER) {
                $ids[$a['PowerID']] = 0;
                $ids[$a['SetpointID']] = 0;
                $ids[$a['CounterID']] = 1;
            }
        }
        foreach ($this->getLoops() as $l) {
            $ids[$l['ActualID']] = 0;
        }
        foreach ($this->getLimits() as $l) {
            $ids[$l['VariableID']] = 0;
        }
        unset($ids[0]);
        return $ids;
    }

    /** Kachel-Grundgerüst: Ansichten in Shadow-DOM (eigene Styles), Detailfenster mit Diagrammen. */
    private function tileShell(int $view): string
    {
        $init = json_encode([
            'ov'   => (string) @$this->GetValue('Overview'),
            'sc'   => (string) @$this->GetValue('Schema'),
            'km'   => (string) @$this->GetValue('Chillers'),
            'view' => max(0, min(3, $view)),
        ], JSON_UNESCAPED_UNICODE | JSON_HEX_TAG | JSON_HEX_AMP | JSON_PARTIAL_OUTPUT_ON_ERROR);
        $font = $this->fontCSS();
        $tpl = (string) @file_get_contents(__DIR__ . '/tile.html');
        return str_replace(['/*FONT*/', '"__INIT__"'], [$font, $init], $tpl);
    }

    // =====================================================================
    // Variablen / Profile / Archiv
    // =====================================================================

    /** [Ident, Name, Typ, Profil, Position, Aggregation (null = nicht loggen, 0 Standard, 1 Zähler)] */
    private function variableDefinitions(): array
    {
        $defs = [
            ['Status', 'Gesamtstatus', 1, 'KAW.Status', 1, 0],
            ['Mode', 'Betriebsart', 1, 'KAW.Mode', 2, 0],
            ['Messages', 'Aktive Meldungen', 3, '~TextBox', 3, null],
            ['Overview', 'Kältezentrale Übersicht', 3, '~HTMLBox', 4, null],
            ['Schema', 'Kältezentrale Schema', 3, '~HTMLBox', 4, null],
            ['Chillers', 'Kältezentrale Kältemaschinen', 3, '~HTMLBox', 4, null],
            ['AuxEToday', 'Pumpen + Steuerung – Strom heute', 2, 'KAW.kWh', 96, null],
            ['AuxEMonth', 'Pumpen + Steuerung – Strom Monat', 2, 'KAW.kWh', 97, null],
            ['AuxEYear', 'Pumpen + Steuerung – Strom Jahr', 2, 'KAW.kWh', 98, null],
            ['CollectiveFault', 'Sammelstörung', 0, '~Alert', 5, 0],
            ['CommONI', 'Kommunikation ONI gestört', 0, '~Alert', 6, 0],
            ['CommEMU', 'Kommunikation EMU gestört', 0, '~Alert', 7, 0],
            ['ActiveChillers', 'Aktive Kältemaschinen', 1, '', 8, 0],

            ['CoolingPower', 'Kälteleistung', 2, 'KAW.kW', 10, 0],
            ['CoolingPowerCalc', 'Kälteleistung berechnet (Durchfluss × ΔT)', 2, 'KAW.kW', 11, 0],
            ['CoolingPowerDeviation', 'Abweichung berechnet/gemessen', 2, 'KAW.Percent', 12, 0],
            ['ElectricPower', 'Elektrische Leistung gesamt', 2, 'KAW.kW', 13, 0],
            ['ElectricPowerGen', 'Elektrische Leistung Kältemaschinen', 2, 'KAW.kW', 13, 0],
            ['ElectricPowerAux', 'Elektrische Leistung Pumpen + Steuerung', 2, 'KAW.kW', 13, 0],
            ['EERGen', 'EER Erzeugung aktuell', 2, 'KAW.EER', 14, 0],
            ['EERGen15', 'EER Erzeugung Ø 15 min', 2, 'KAW.EER', 14, 0],
            ['EER', 'System-EER aktuell', 2, 'KAW.EER', 14, 0],
            ['EERSys15', 'System-EER Ø 15 min', 2, 'KAW.EER', 14, 0],
            ['DataCoverageToday', 'Datenabdeckung heute', 2, 'KAW.Percent', 15, null],

            ['ElecToday', 'Strom gesamt heute', 2, 'KAW.kWh', 20, null],
            ['ElecYesterday', 'Strom gesamt Vortag', 2, 'KAW.kWh', 21, null],
            ['CoolToday', 'Kälteenergie heute', 2, 'KAW.kWh', 22, null],
            ['CoolYesterday', 'Kälteenergie Vortag', 2, 'KAW.kWh', 23, null],
            ['EERGenToday', 'EER Erzeugung heute', 2, 'KAW.EER', 24, null],
            ['EERGenYesterday', 'EER Erzeugung Vortag', 2, 'KAW.EER', 24, 0],
            ['EERToday', 'System-EER heute', 2, 'KAW.EER', 25, null],
            ['EERYesterday', 'System-EER Vortag', 2, 'KAW.EER', 25, 0],
            ['CoolTotal', 'Kälteenergie gesamt (Zähler)', 2, 'KAW.kWh', 26, 1],
            ['OutdoorAvgToday', 'Außentemperatur Mittel heute', 2, 'KAW.Temp', 27, null],

            ['ElecMonth', 'EnPI Strom Monat', 2, 'KAW.kWh', 30, null],
            ['ElecPrevMonth', 'EnPI Strom Vormonat', 2, 'KAW.kWh', 31, null],
            ['ElecYear', 'EnPI Strom Jahr', 2, 'KAW.kWh', 32, null],
            ['ElecPrevYear', 'EnPI Strom Vorjahr', 2, 'KAW.kWh', 33, null],
            ['CoolMonth', 'EnPI Kälteenergie Monat', 2, 'KAW.kWh', 34, null],
            ['CoolPrevMonth', 'EnPI Kälteenergie Vormonat', 2, 'KAW.kWh', 35, null],
            ['CoolYear', 'EnPI Kälteenergie Jahr', 2, 'KAW.kWh', 36, null],
            ['CoolPrevYear', 'EnPI Kälteenergie Vorjahr', 2, 'KAW.kWh', 37, null],
            ['EERGenMonth', 'EnPI EER Erzeugung Monat', 2, 'KAW.EER', 38, 0],
            ['EERGenYear', 'EnPI EER Erzeugung Jahr', 2, 'KAW.EER', 38, 0],
            ['EERGen12M', 'EnPI EER Erzeugung 12 Monate', 2, 'KAW.EER', 38, 0],
            ['EERMonth', 'EnPI System-EER Monat', 2, 'KAW.EER', 39, 0],
            ['EERPrevMonth', 'EnPI System-EER Vormonat', 2, 'KAW.EER', 39, null],
            ['EERYear', 'EnPI System-JAZ (System-EER Jahr)', 2, 'KAW.EER', 40, 0],
            ['EERPrevYear', 'EnPI System-JAZ Vorjahr', 2, 'KAW.EER', 40, null],
            ['EERSys12M', 'EnPI System-EER 12 Monate', 2, 'KAW.EER', 41, 0],
            ['AuxShareMonth', 'EnPI Anteil Pumpen + Steuerung Monat', 2, 'KAW.Percent', 41, 0],
            ['AuxShareYear', 'EnPI Anteil Pumpen + Steuerung Jahr', 2, 'KAW.Percent', 41, null],
            ['SECMonth', 'EnPI spez. Stromverbrauch Monat', 2, 'KAW.SEC', 42, 0],
            ['SECYear', 'EnPI spez. Stromverbrauch Jahr', 2, 'KAW.SEC', 43, null],
            ['FreeCoolShareMonth', 'EnPI Freikühlanteil Monat', 2, 'KAW.Percent', 44, 0],
            ['FreeCoolShareYear', 'EnPI Freikühlanteil Jahr', 2, 'KAW.Percent', 45, null],
            ['CDDMonth', 'Kühlgradtage Monat', 2, 'KAW.Kd', 46, null],
            ['CDDYear', 'Kühlgradtage Jahr', 2, 'KAW.Kd', 47, null],
            ['CO2Month', 'CO₂ Monat', 2, 'KAW.kg', 48, null],
            ['CO2Year', 'CO₂ Jahr', 2, 'KAW.kg', 49, null],
            ['BaselineExpectedMonth', 'Baseline-Erwartung Monat (abgeschl. Tage)', 2, 'KAW.kWh', 52, null],
            ['BaselineDeviationMonth', 'Abweichung zur Baseline Monat', 2, 'KAW.Percent', 53, 0],
            ['CUSUM', 'CUSUM seit Baseline (negativ = Einsparung)', 2, 'KAW.kWh', 54, 0],

            ['Power15', 'Leistung 15-min-Mittel', 2, 'KAW.kW', 60, 0],
            ['Power15MaxToday', '15-min-Spitze heute', 2, 'KAW.kW', 61, null],
            ['Power15MaxMonth', '15-min-Spitze Monat', 2, 'KAW.kW', 62, null],
            ['Power15MaxYear', '15-min-Spitze Jahr', 2, 'KAW.kW', 63, null],

            ['VoltageImbalance', 'Spannungsunsymmetrie', 2, 'KAW.Percent', 70, 0],
            ['CurrentImbalance', 'Stromunsymmetrie', 2, 'KAW.Percent', 71, 0],
            ['VoltageDeviationMax', 'Max. Spannungsabweichung', 2, 'KAW.Percent', 72, 0],
            ['PowerFactorAvg', 'Leistungsfaktor cos φ (Mittel)', 2, 'KAW.Factor', 73, 0],
            ['PowerFailuresToday', 'Spannungsausfälle heute', 1, '', 74, null],

            ['SupplyReturnSpread', 'Spreizung Werkzeugkühlung Kreis 1 (RL − VL)', 2, 'KAW.Kelvin', 80, 0],
            ['SupplyReturnSpread2', 'Spreizung Werkzeugkühlung Kreis 2 (RL − VL)', 2, 'KAW.Kelvin', 80, 0],
            ['PressureDeviation', 'Druckabweichung zum Sollwert', 2, 'KAW.Bar', 81, 0],
            ['PumpsRunning', 'Pumpen in Betrieb', 1, '', 85, 0],
            ['FansRunning', 'Freikühler-Lüfter in Betrieb', 1, '', 86, 0],
            ['FanHoursToday', 'Freikühler-Lüfterlaufzeit heute', 2, 'KAW.Hours', 87, null],
            ['FanHoursMonth', 'EnPI Freikühler-Lüfterlaufzeit Monat', 2, 'KAW.Hours', 87, null],
            ['FanHoursYear', 'EnPI Freikühler-Lüfterlaufzeit Jahr', 2, 'KAW.Hours', 87, null],
            ['FanHoursPerMWhMonth', 'EnPI Lüfterstunden je MWh Kälte Monat', 2, 'KAW.HoursMWh', 88, 0],
            ['FreeCoolHoursMonth', 'EnPI Stunden Freikühlbetrieb Monat', 2, 'KAW.Hours', 88, null],
            ['MixedHoursMonth', 'EnPI Stunden Mischbetrieb Monat', 2, 'KAW.Hours', 88, null],
            ['FreeCoolHoursYear', 'EnPI Stunden Freikühlbetrieb Jahr', 2, 'KAW.Hours', 88, null],
        ];
        foreach ($this->getLoops() as $i => $l) {
            if ($l['ActualID'] > 0 && $l['SetpointID'] > 0) {
                $defs[] = ["LOOP{$i}_Setpoint", 'Regelkreis ' . $l['Name'] . ' – Sollwert', 2, 'KAW.Temp', 90, 0];
                $defs[] = ["LOOP{$i}_Deviation", 'Regelkreis ' . $l['Name'] . ' – Abweichung', 2, 'KAW.Kelvin', 90, 0];
            }
        }
        foreach ($this->getActuators() as $i => $a) {
            if ($a['VariableID'] > 0) {
                $defs[] = ["ACT{$i}_Value", 'Stellglied ' . $a['Name'], 2, 'KAW.Percent', 92, 0];
            }
        }
        if ($this->ReadPropertyFloat('EnergyPrice') > 0) {
            $defs[] = ['CostMonth', 'Stromkosten Monat', 2, 'KAW.EUR', 50, null];
            $defs[] = ['CostYear', 'Stromkosten Jahr', 2, 'KAW.EUR', 51, null];
        }
        foreach ($this->getAggregates() as $i => $a) {
            if (!$this->aggConfigured($a)) {
                continue;
            }
            $p = 100 + $i * 10;
            $defs[] = ["A{$i}_State", $this->aggTitle($a) . ' – Status', 1, 'KAW.AggState', $p, 0];
            $defs[] = ["A{$i}_Power", $this->aggTitle($a) . ' – Leistung', 2, 'KAW.kW', $p, 0];
            if ($a['SetpointID'] > 0) {
                $defs[] = ["A{$i}_Setpoint", $this->aggTitle($a) . ' – Sollwert', 2, 'KAW.Temp', $p, 0];
            }
            $defs[] = ["A{$i}_Hours", $this->aggTitle($a) . ' – Betriebsstunden', 2, 'KAW.Hours', $p + 1, 1];
            $defs[] = ["A{$i}_HoursToday", $this->aggTitle($a) . ' – Laufzeit heute', 2, 'KAW.Hours', $p + 2, null];
            $defs[] = ["A{$i}_StartsToday", $this->aggTitle($a) . ' – Starts heute', 1, '', $p + 3, null];
            $defs[] = ["A{$i}_StartsTotal", $this->aggTitle($a) . ' – Starts gesamt', 1, '', $p + 4, 1];
            if ($a['Type'] === self::TYPE_CHILLER && $a['CounterID'] > 0) {
                $defs[] = ["A{$i}_EToday", $this->aggTitle($a) . ' – Strom heute', 2, 'KAW.kWh', $p + 5, null];
                $defs[] = ["A{$i}_EMonth", $this->aggTitle($a) . ' – Strom Monat', 2, 'KAW.kWh', $p + 6, null];
                $defs[] = ["A{$i}_EYear", $this->aggTitle($a) . ' – Strom Jahr', 2, 'KAW.kWh', $p + 7, null];
            }
        }
        return $defs;
    }

    private function maintainVariables(): void
    {
        $keep = [];
        foreach ($this->variableDefinitions() as [$ident, $name, $type, $profile, $pos]) {
            $this->MaintainVariable($ident, $name, $type, $profile, $pos, true);
            $keep[$ident] = true;
        }
        $optional = ['CostMonth', 'CostYear'];
        for ($i = 0; $i < 20; $i++) {
            array_push($optional, "LOOP{$i}_Setpoint", "LOOP{$i}_Deviation", "ACT{$i}_Value");
        }
        for ($i = 0; $i < self::MAX_AGGREGATES; $i++) {
            foreach (['State', 'Power', 'Setpoint', 'Hours', 'HoursToday', 'StartsToday', 'StartsTotal'] as $suffix) {
                $optional[] = "A{$i}_{$suffix}";
            }
        }
        foreach ($optional as $ident) {
            if (!isset($keep[$ident])) {
                $this->MaintainVariable($ident, '', 1, '', 0, false);
            }
        }
    }

    private function baselineKey(): string
    {
        return $this->ReadPropertyString('BaselineFrom') . '|' . $this->ReadPropertyString('BaselineTo');
    }

    private function baselineDone(): bool
    {
        return $this->ReadAttributeString('BaselineDone') === $this->baselineKey();
    }

    private function chillerMetersConfigured(): bool
    {
        foreach ($this->getAggregates() as $a) {
            if ($a['Type'] === self::TYPE_CHILLER && ($a['PowerID'] > 0 || $a['CounterID'] > 0)) {
                return true;
            }
        }
        return false;
    }

    private function aggConfigured(array $a): bool
    {
        return $a['VariableID'] > 0 || $a['PowerID'] > 0 || $a['CounterID'] > 0 || $a['HoursID'] > 0;
    }

    private function hasIdent(string $ident): bool
    {
        return (bool) @$this->GetIDForIdent($ident);
    }

    private function createProfiles(): void
    {
        $this->profile('KAW.Status', 1, '', '', 0, [
            [0, 'OK', 'Ok', 0x2E9E44], [1, 'Hinweis', 'Information', 0x3B82F6],
            [2, 'Warnung', 'Warning', 0xF59E0B], [3, 'Störung', 'Alert', 0xDC2626],
        ]);
        $this->profile('KAW.Mode', 1, '', '', 0, [
            [0, 'Stillstand', 'Sleep', -1], [1, 'Freikühlung', 'Snowflake', 0x3B82F6],
            [2, 'Mischbetrieb', 'Shuffle', 0x8B5CF6], [3, 'Kältemaschinenbetrieb', 'Gear', 0xF59E0B],
        ]);
        $this->profile('KAW.AggState', 1, '', '', 0, [
            [0, 'Aus', '', -1], [1, 'Ein', '', 0x2E9E44], [2, 'Störung', '', 0xDC2626],
            [3, 'Ein + Störung', '', 0xDC2626], [4, 'Sperre', '', 0xF59E0B], [5, 'Ein + Sperre', '', 0xF59E0B],
        ]);
        $this->profile('KAW.kW', 2, '', ' kW', 1);
        $this->profile('KAW.kWh', 2, '', ' kWh', 0);
        $this->profile('KAW.EER', 2, '', '', 2);
        $this->profile('KAW.Percent', 2, '', ' %', 1);
        $this->profile('KAW.Hours', 2, '', ' h', 1);
        $this->profile('KAW.HoursMWh', 2, '', ' h/MWh', 2);
        $this->profile('KAW.Kelvin', 2, '', ' K', 2);
        $this->profile('KAW.Bar', 2, '', ' bar', 2);
        $this->profile('KAW.Temp', 2, '', ' °C', 1);
        $this->profile('KAW.Factor', 2, '', '', 2);
        $this->profile('KAW.SEC', 2, '', ' kWh/MWh', 1);
        $this->profile('KAW.Kd', 2, '', ' Kd', 1);
        $this->profile('KAW.kg', 2, '', ' kg', 0);
        $this->profile('KAW.EUR', 2, '', ' €', 2);
    }

    private function profile(string $name, int $type, string $prefix, string $suffix, int $digits, array $assoc = []): void
    {
        if (!IPS_VariableProfileExists($name)) {
            IPS_CreateVariableProfile($name, $type);
        }
        IPS_SetVariableProfileText($name, $prefix, $suffix);
        if ($type === 2) {
            IPS_SetVariableProfileDigits($name, $digits);
        }
        foreach ($assoc as [$value, $text, $icon, $color]) {
            IPS_SetVariableProfileAssociation($name, $value, $text, $icon, $color);
        }
    }

    private function enableLogging(): void
    {
        $aid = $this->archiveID();
        if ($aid === 0) {
            return;
        }
        $changed = false;
        foreach ($this->variableDefinitions() as [$ident, , , , , $aggregation]) {
            if ($aggregation === null) {
                continue;
            }
            $vid = @$this->GetIDForIdent($ident);
            if ($vid && !AC_GetLoggingStatus($aid, $vid)) {
                AC_SetLoggingStatus($aid, $vid, true);
                AC_SetAggregationType($aid, $vid, $aggregation);
                $changed = true;
            }
        }
        if ($this->ReadPropertyBoolean('LogSources')) {
            foreach ($this->sourceLogList() as $vid => $aggType) {
                if (IPS_VariableExists($vid) && !AC_GetLoggingStatus($aid, $vid)) {
                    AC_SetLoggingStatus($aid, $vid, true);
                    AC_SetAggregationType($aid, $vid, $aggType);
                    $changed = true;
                }
            }
        }
        if ($changed) {
            IPS_ApplyChanges($aid);
        }
    }

    private function archiveID(): int
    {
        $ids = IPS_GetInstanceListByModuleID(self::ARCHIVE_GUID);
        return count($ids) ? (int) $ids[0] : 0;
    }

    // =====================================================================
    // Hilfsfunktionen
    // =====================================================================

    private function allSourceIDs(): array
    {
        $ids = [];
        foreach (array_keys(self::SOURCES) as $p) {
            $id = $this->ReadPropertyInteger($p);
            if ($id > 0) {
                $ids[] = $id;
            }
        }
        foreach ($this->getAggregates() as $a) {
            foreach (['VariableID', 'PowerID', 'CounterID', 'HoursID', 'SetpointID'] as $k) {
                if ($a[$k] > 0) {
                    $ids[] = $a[$k];
                }
            }
        }
        foreach ($this->getAlarms() as $a) {
            if ($a['VariableID'] > 0) {
                $ids[] = $a['VariableID'];
            }
        }
        foreach ($this->getLimits() as $l) {
            if ($l['VariableID'] > 0) {
                $ids[] = $l['VariableID'];
            }
        }
        foreach ($this->getLoops() as $l) {
            foreach (['ActualID', 'SetpointID'] as $k) {
                if ($l[$k] > 0) {
                    $ids[] = $l[$k];
                }
            }
        }
        foreach ($this->getActuators() as $a) {
            if ($a['VariableID'] > 0) {
                $ids[] = $a['VariableID'];
            }
        }
        return array_values(array_unique($ids));
    }

    private function read(string $property): ?float
    {
        $id = $this->ReadPropertyInteger($property);
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return null;
        }
        return (float) GetValue($id);
    }

    private function readScaled(string $property, string $factorProperty): ?float
    {
        $v = $this->read($property);
        return $v === null ? null : $v * $this->ReadPropertyFloat($factorProperty);
    }

    private function ageOf(string $property, string $field, int $now): ?int
    {
        $id = $this->ReadPropertyInteger($property);
        if ($id <= 0 || !IPS_VariableExists($id)) {
            return null;
        }
        return $now - (int) IPS_GetVariable($id)[$field];
    }

    private function ratio($num, $den): float
    {
        return ($num !== null && $den !== null && $den > 0.5) ? (float) $num / (float) $den : 0.0;
    }

    private function isDate(string $s): bool
    {
        return (bool) preg_match('/^\d{4}-\d{2}-\d{2}$/', $s);
    }

    private function fmt($v, int $digits): string
    {
        return number_format((float) ($v ?? 0.0), $digits, ',', '.');
    }

    private function csv($v, int $digits): string
    {
        return $v === null ? '' : number_format((float) $v, $digits, ',', '');
    }
}
