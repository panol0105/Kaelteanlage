<?php

declare(strict_types=1);

/**
 * Kälteanlage Ansicht – zusätzliche Kachel (HTML-SDK) für eine Ansicht der Instanz „Kälteanlage Auswertung“.
 * Rechnet nichts selbst: übernimmt das HTML der Auswertung und reicht Detail-Anfragen an sie weiter.
 */
class KaelteanlageAnsicht extends IPSModule
{
    private const IDENTS = ['Overview' => 'ov', 'Schema' => 'sc', 'Chillers' => 'km'];

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyInteger('SourceID', 0);
        $this->RegisterPropertyInteger('View', 2);
        if (method_exists($this, 'SetVisualizationType')) {
            $this->SetVisualizationType(1);
        }
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        foreach ($this->GetMessageList() as $sender => $messages) {
            foreach ($messages as $message) {
                $this->UnregisterMessage($sender, $message);
            }
        }
        foreach ($this->GetReferenceList() as $ref) {
            $this->UnregisterReference($ref);
        }
        $src = $this->ReadPropertyInteger('SourceID');
        if ($src <= 0 || !IPS_InstanceExists($src)) {
            $this->SetStatus(104);
            return;
        }
        $this->RegisterReference($src);
        foreach (array_keys(self::IDENTS) as $ident) {
            $vid = @IPS_GetObjectIDByIdent($ident, $src);
            if ($vid) {
                $this->RegisterMessage($vid, VM_UPDATE);
            }
        }
        $this->SetStatus(102);
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message !== VM_UPDATE) {
            return;
        }
        $view = $this->ReadPropertyInteger('View');
        $ident = IPS_GetObject($SenderID)['ObjectIdent'] ?? '';
        $key = self::IDENTS[$ident] ?? '';
        if ($key === '' || ($view !== 0 && $key !== [1 => 'ov', 2 => 'sc', 3 => 'km'][$view])) {
            return;
        }
        $this->UpdateVisualizationValue((string) json_encode(['t' => 'v', $key => (string) GetValueString($SenderID)], JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR));
    }

    public function GetVisualizationTile(): string
    {
        $src = $this->ReadPropertyInteger('SourceID');
        if ($src <= 0 || !IPS_InstanceExists($src)) {
            return '<div style="font-family:sans-serif;padding:16px;color:#5d6778">Bitte in der Konfiguration die Instanz „Kälteanlage Auswertung“ auswählen.</div>';
        }
        return KAW_GetTileShell($src, $this->ReadPropertyInteger('View'));
    }

    public function RequestAction($Ident, $Value)
    {
        if ($Ident === 'Detail') {
            $src = $this->ReadPropertyInteger('SourceID');
            if ($src > 0 && IPS_InstanceExists($src)) {
                $this->UpdateVisualizationValue(KAW_GetDetail($src, (string) $Value));
            }
            return;
        }
        throw new Exception('Ungültiger Ident ' . $Ident);
    }
}
