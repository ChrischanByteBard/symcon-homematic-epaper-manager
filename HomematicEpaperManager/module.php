<?php

class HomematicEpaperManager extends IPSModule
{
    private const BUTTONS = ['TopShort', 'BottomShort', 'TopLong', 'BottomLong'];

    public function Create()
    {
        parent::Create();
        $this->RegisterPropertyInteger('DisplayID', 0);
        // Keep legacy semantics until the installed firmware is confirmed.
        $this->RegisterPropertyBoolean('ExplicitClear', false);
        $this->RegisterPropertyBoolean('AutoEnabled', false);
        $this->RegisterPropertyInteger('AutoMinutes', 30);
        $this->RegisterPropertyInteger('GapSeconds', 5);
        $this->RegisterPropertyInteger('ButtonDelaySeconds', 5);
        $this->RegisterPropertyInteger('DutyCycleID', 0);
        $this->RegisterPropertyInteger('DutyBlockPercent', 80);
        $this->RegisterPropertyInteger('DutyResumePercent', 60);
        $this->RegisterPropertyInteger('DutyMaxAgeMinutes', 0);
        $this->RegisterPropertyInteger('MaxAttemptsPerHour', 15);
        $this->RegisterPropertyString('Lines', json_encode($this->DefaultLines()));
        $defaults = ['TopShort' => 'refresh', 'BottomShort' => 'next', 'TopLong' => 'home', 'BottomLong' => 'previous'];
        foreach (self::BUTTONS as $key) {
            $this->RegisterPropertyInteger($key . 'ID', 0);
            $this->RegisterPropertyString($key . 'Action', $defaults[$key]);
        }

        $this->RegisterAttributeString('ButtonSubscriptions', '[]');
        $this->RegisterAttributeString('LastSnapshot', '');
        $this->RegisterAttributeInteger('LastAttempt', 0);
        $this->RegisterAttributeFloat('ButtonQuietUntil', 0.0);
        $this->RegisterAttributeBoolean('Pending', false);
        $this->RegisterAttributeBoolean('ForcePending', false);
        $this->RegisterAttributeBoolean('AutoPending', false);
        $this->RegisterAttributeString('AttemptHistory', '[]');
        $this->RegisterAttributeBoolean('DutyBlocked', false);

        $this->RegisterVariableInteger('Page', 'Gewählte Seite', '', 10);
        $this->RegisterVariableInteger('AcceptedPage', 'Zuletzt angenommene Seite', '', 20);
        $this->RegisterVariableInteger('AcceptedAt', 'Letzte Annahme durch CCU', '~UnixTimestamp', 30);
        $this->RegisterVariableInteger('Attempts', 'Sendeversuche', '', 40);
        $this->RegisterVariableInteger('Accepted', 'Von CCU angenommen', '', 50);
        $this->RegisterVariableString('LastStatus', 'Letzter Übertragungsstatus', '', 60);
        $this->RegisterVariableString('Rendered', 'Vorschau der gewählten Seite', '', 70);
        $this->RegisterVariableInteger('AttemptsLastHour', 'Sendeversuche letzte 60 Minuten', '', 80);
        $this->RegisterVariableBoolean('GuardBlocked', 'Funkschutz: Sendesperre', '', 90);
        $this->RegisterVariableString('GuardState', 'Funkschutz: Status', '', 100);

        $this->RegisterTimer('AutoCheck', 0, 'HEPM_AutoCheck($_IPS["TARGET"]);');
        $this->RegisterTimer('SendPending', 0, 'HEPM_SendPending($_IPS["TARGET"]);');
        $this->RegisterTimer('GuardCheck', 0, 'HEPM_GuardCheck($_IPS["TARGET"]);');
    }

    public function ApplyChanges()
    {
        parent::ApplyChanges();
        $this->SetTimerInterval('GuardCheck', 0);
        $this->SetTimerInterval('AutoCheck', 0);
        $this->SetTimerInterval('SendPending', 0);
        $this->WriteAttributeBoolean('Pending', false);
        $this->WriteAttributeBoolean('ForcePending', false);
        $this->WriteAttributeBoolean('AutoPending', false);
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        foreach ((array) json_decode($this->ReadAttributeString('ButtonSubscriptions'), true) as $id) {
            $this->UnregisterMessage((int) $id, VM_UPDATE);
        }
        $this->WriteAttributeString('ButtonSubscriptions', '[]');
        foreach ($this->GetReferenceList() as $id) {
            $this->UnregisterReference($id);
        }
        try {
            $pages = $this->Pages();
            if (!isset($pages[$this->GetValue('Page')])) {
                $this->SetValue('Page', (int) array_key_first($pages));
            }
            $this->UpdatePreview($pages, $this->GetValue('Page'));
            $target = $this->ReadPropertyInteger('DisplayID');
            if ($target === 0) {
                $this->SetStatus(104);
                $this->Status('Bitte Extended Display-Instanz auswählen.');
                return;
            }
            if (!$this->TargetValid()) {
                $this->SetStatus(201);
                $this->Status('Die gewählte Instanz ist keine gültige Homematic-Extended-ePaper-Instanz.');
                return;
            }
            $this->RegisterReference($target);
            $refs = [];
            foreach ($pages as $page) {
                foreach ($page as $row) {
                    $vid = (int) ($row['VariableID'] ?? 0);
                    if ($vid > 0 && IPS_VariableExists($vid)) {
                        $refs[$vid] = true;
                    }
                }
            }

            $dutyID = $this->ReadPropertyInteger('DutyCycleID');
            if ($dutyID > 0 && IPS_VariableExists($dutyID) && IPS_GetParent($dutyID) !== $this->InstanceID) {
                $refs[$dutyID] = true;
            }
            $buttons = $this->ButtonMap();
            foreach ($buttons as $vid => $action) {
                $refs[$vid] = true;
                if ($action !== 'none') {
                    $this->RegisterMessage($vid, VM_UPDATE);
                }
            }
            $this->WriteAttributeString('ButtonSubscriptions', json_encode(array_keys($buttons)));
            foreach (array_keys($refs) as $vid) {
                $this->RegisterReference($vid);
            }
            $this->SetStatus(102);
            $this->Locked(function () {
                $this->EvaluateGuard();
            });
            $this->SetTimerInterval('GuardCheck', 30000);
            $this->Status('Bereit. Keine Übertragung durch Konfigurationsänderung.');
            if ($this->ReadPropertyBoolean('AutoEnabled')) {
                $this->SetTimerInterval('AutoCheck', 30000);
            }
        } catch (Throwable $e) {
            $this->SetStatus(202);
            $this->Status($e->getMessage());
        }
    }

    public function MessageSink($TimeStamp, $SenderID, $Message, $Data)
    {
        if ($Message === IPS_KERNELMESSAGE && ($Data[0] ?? null) === KR_READY) {
            $this->ApplyChanges();
            return;
        }
        if ($Message !== VM_UPDATE || $this->GetStatus() !== 102 || !($Data[0] ?? false)) {
            return;
        }
        try {
            $buttons = $this->ButtonMap();
        } catch (Throwable $e) {
            $this->Status($e->getMessage());
            return;
        }
        $action = $buttons[$SenderID] ?? 'none';
        $this->SendDebug('Taster', $SenderID . ': ' . $action, 0);
        if (in_array($action, ['refresh', 'next', 'previous', 'home'], true)) {
            $this->RequestDisplay($action, 0, false, true);
        }
    }

    public function Preview(): string
    {
        try {
            return $this->UpdatePreview($this->Pages(), $this->GetValue('Page'));
        } catch (Throwable $e) {
            return 'Vorschau nicht möglich: ' . $e->getMessage();
        }
    }

    public function ShowPage(int $page): string
    {
        return $this->RequestDisplay('page', $page, false);
    }

    public function Home(): string
    {
        return $this->RequestDisplay('home', 0, false);
    }

    public function NextPage(): string
    {
        return $this->RequestDisplay('next', 0, false);
    }

    public function PreviousPage(): string
    {
        return $this->RequestDisplay('previous', 0, false);
    }

    public function Refresh(bool $force): string
    {
        return $this->RequestDisplay('refresh', 0, $force);
    }

    public function AutoCheck(): void
    {
        if (!$this->ReadPropertyBoolean('AutoEnabled') || $this->GetStatus() !== 102) {
            return;
        }
        $this->Locked(function () {
            if ($this->ReadAttributeBoolean('Pending')) {
                return;
            }
            $interval = max(1, $this->ReadPropertyInteger('AutoMinutes')) * 60;
            if (time() - $this->ReadAttributeInteger('LastAttempt') < $interval) {
                return;
            }
            $pages = $this->Pages();
            $page = $this->SelectedPage($pages);
            $candidate = $this->Render($pages, $page);
            $this->SetValue('Rendered', $this->PreviewText($candidate));
            if (!$this->RelevantChange($candidate)) {
                return;
            }
            $this->Queue(false, true);
        });
    }

    public function GuardCheck(): void
    {
        if ($this->GetStatus() !== 102) {
            return;
        }
        // Local diagnostic refresh only; this timer never requests a radio transmission.
        $this->Locked(function () {
            $this->EvaluateGuard();
        });
    }

    public function SendPending(): void
    {
        $this->Locked(function () {
            // Stop the timer only inside the lock. A concurrent queue operation can safely re-arm it.
            $this->SetTimerInterval('SendPending', 0);
            if (!$this->ReadAttributeBoolean('Pending')) {
                return;
            }
            if ($this->GetStatus() !== 102 || !$this->TargetValid()) {
                $this->ClearPending();
                $this->Status('Übertragung abgebrochen: Display nicht verfügbar.');
                return;
            }
            $remainingMs = $this->SendDelayMs();
            if ($remainingMs > 0) {
                $this->SetTimerInterval('SendPending', $remainingMs + 100);
                return;
            }

            $force = $this->ReadAttributeBoolean('ForcePending');
            $automatic = $this->ReadAttributeBoolean('AutoPending');
            if ($automatic && !$this->ReadPropertyBoolean('AutoEnabled')) {
                $this->ClearPending();
                $this->Status('Automatik deaktiviert. Keine Funkübertragung.');
                return;
            }
            $pages = $this->Pages();
            $candidate = $this->Render($pages, $this->SelectedPage($pages));
            $this->SetValue('Rendered', $this->PreviewText($candidate));
            $last = $this->LastSnapshot();
            if (!$force && $this->SamePayload($last, $candidate)) {
                $this->ClearPending();
                $this->Status('Inhalt unverändert. Keine Funkübertragung.');
                return;
            }

            if ($automatic && !$force && !$this->RelevantChange($candidate)) {
                $this->ClearPending();
                $this->Status('Keine relevante Änderung. Keine Funkübertragung.');
                return;
            }

            // The very last check before calling the driver applies to every attempt,
            // even an explicit forced refresh. A blocked request causes no RF call.
            $guard = $this->EvaluateGuard();
            if ($guard !== '') {
                $message = 'Übertragung vorgemerkt – Funkschutz: ' . $guard;
                if ($this->GetValue('LastStatus') !== $message) {
                    $this->Status($message);
                }
                $this->SetTimerInterval('SendPending', 30000);
                return;
            }

            $this->ClearPending();
            $payload = $candidate['payload'];
            $this->RecordAttempt();
            $this->WriteAttributeInteger('LastAttempt', time());
            $this->SetValue('Attempts', $this->GetValue('Attempts') + 1);
            $this->SendDebug('Senden', json_encode($payload, JSON_UNESCAPED_UNICODE), 0);
            try {
                $ok = HM_WriteValueDisplay(
                    $candidate['target'],
                    $payload[0]['text'], $payload[0]['icon'],
                    $payload[1]['text'], $payload[1]['icon'],
                    $payload[2]['text'], $payload[2]['icon']
                );
            } catch (Throwable $e) {
                // Invalidate the picture state on uncertain transmission.
                $this->WriteAttributeString('LastSnapshot', '');
                $this->Status('Fehler beim Senden: ' . $e->getMessage());
                return;
            } finally {
                // Gap starts after the call returns, not while it is still running.
                $this->WriteAttributeInteger('LastAttempt', time());
                $this->EvaluateGuard();
            }
            if ($ok === true) {
                $this->WriteAttributeString('LastSnapshot', json_encode($candidate, JSON_UNESCAPED_UNICODE));
                $this->SetValue('Accepted', $this->GetValue('Accepted') + 1);
                $this->SetValue('AcceptedAt', time());
                $this->SetValue('AcceptedPage', $candidate['page']);
                $this->Status('Von CCU angenommen (keine Display-Lesebestätigung).');
            } else {
                $this->WriteAttributeString('LastSnapshot', '');
                $this->Status('CCU hat die Übertragung nicht bestätigt. Kein sofortiger Retry.');
            }
        });
    }

    private function RequestDisplay(string $mode, int $page, bool $force, bool $fromButton = false): string
    {
        return $this->Locked(function () use ($mode, $page, $force, $fromButton) {
            if ($this->GetStatus() !== 102 || !$this->TargetValid()) {
                return 'Display-Instanz nicht einsatzbereit. Bitte Konfiguration prüfen.';
            }
            $pages = $this->Pages();
            $ids = array_keys($pages);
            $current = $this->SelectedPage($pages);
            $index = array_search($current, $ids, true);
            switch ($mode) {
                case 'home': $page = $ids[0]; break;
                case 'next': $page = $ids[($index + 1) % count($ids)]; break;
                case 'previous': $page = $ids[($index + count($ids) - 1) % count($ids)]; break;
                case 'refresh': $page = $current; break;
            }
            if (!isset($pages[$page])) {
                return 'Seite ' . $page . ' ist nicht vorhanden.';
            }
            if ($fromButton) {
                // Debounce the physical button and give the CCU/device time to complete its telegram.
                // Each new press extends this quiet period without blocking the message handler.
                $delay = max(0, min(30, $this->ReadPropertyInteger('ButtonDelaySeconds')));
                $this->WriteAttributeFloat('ButtonQuietUntil', microtime(true) + $delay);
                $this->SendDebug('Taster-Wartezeit', $delay . ' s', 0);
            }
            $this->SetValue('Page', $page);
            $this->UpdatePreview($pages, $page);
            $this->Queue($force);
            return 'Seite ' . $page . ' vorgemerkt. Ergebnis siehe Letzter Übertragungsstatus.';
        }) ?? 'Modul beschäftigt oder Fehler. Bitte Status und Debug prüfen.';
    }

    private function Queue(bool $force, bool $automatic = false): void
    {
        $this->WriteAttributeBoolean('Pending', true);
        $this->WriteAttributeBoolean('AutoPending', $automatic);
        $this->WriteAttributeBoolean('ForcePending', $force || $this->ReadAttributeBoolean('ForcePending'));
        $remainingMs = $this->SendDelayMs();
        $this->SetTimerInterval('SendPending', max(100, $remainingMs + 100));
        $this->Status('Seite ' . $this->GetValue('Page') . ' vorgemerkt' .
            ($remainingMs > 0 ? ' (Wartezeit ' . round($remainingMs / 1000, 1) . ' s).' : '.'));
    }

    private function ClearPending(): void
    {
        $this->WriteAttributeBoolean('Pending', false);
        $this->WriteAttributeBoolean('ForcePending', false);
        $this->WriteAttributeBoolean('AutoPending', false);
    }

    private function RecentAttempts(): array
    {
        $stored = $this->ReadAttributeString('AttemptHistory');
        $history = json_decode($stored, true);
        $cutoff = time() - 3600;
        $recent = array_values(array_filter(is_array($history) ? $history : [], static function ($stamp) use ($cutoff) {
            return is_int($stamp) && $stamp > $cutoff;
        }));
        $encoded = json_encode($recent);
        if ($stored !== $encoded) {
            $this->WriteAttributeString('AttemptHistory', $encoded);
        }
        return $recent;
    }

    private function RecordAttempt(): void
    {
        $recent = $this->RecentAttempts();
        $recent[] = time();
        // Persist before the driver call so failed calls and service restarts count.
        $this->WriteAttributeString('AttemptHistory', json_encode($recent));
        $this->SetValue('AttemptsLastHour', count($recent));
    }

    // Returns a reason for blocking, or an empty string when sending is permitted.
    // Called with the instance semaphore held. Never queries the CCU over radio.
    private function EvaluateGuard(): string
    {
        $attempts = count($this->RecentAttempts());
        $max = $this->ReadPropertyInteger('MaxAttemptsPerHour');
        $id = $this->ReadPropertyInteger('DutyCycleID');
        $block = $this->ReadPropertyInteger('DutyBlockPercent');
        $resume = $this->ReadPropertyInteger('DutyResumePercent');
        $maxAge = $this->ReadPropertyInteger('DutyMaxAgeMinutes');
        $reasons = [];
        $dutyText = 'Duty Cycle nicht eingebunden';
        if ($max < 1 || $max > 120) {
            $reasons[] = 'Ungültiges Stundenlimit';
        } elseif ($attempts >= $max) {
            $reasons[] = 'Stundenlimit erreicht';
        }
        if ($id === 0) {
            $this->WriteAttributeBoolean('DutyBlocked', false);
        } elseif ($resume < 1 || $block > 100 || $resume >= $block || $maxAge < 0 || $maxAge > 1440) {
            $reasons[] = 'Ungültige Duty-Cycle-Grenzen';
        } else {
            // Fail closed on missing, invalid or optionally stale readings.
            try {
                if ($id < 0 || !IPS_VariableExists($id) || IPS_GetParent($id) === $this->InstanceID) {
                    throw new RuntimeException('Variable fehlt oder ist eigene Statusvariable');
                }
                $variable = IPS_GetVariable($id);
                if (!in_array($variable['VariableType'], [1, 2], true)) {
                    throw new RuntimeException('Integer- oder Float-Variable erforderlich');
                }
                $raw = GetValue($id);
                if ((!is_int($raw) && !is_float($raw)) || !is_finite((float) $raw) || $raw < 0 || $raw > 100) {
                    throw new RuntimeException('Wert außerhalb 0–100 %');
                }
                $updated = (int) ($variable['VariableUpdated'] ?? 0);
                if ($updated <= 0) {
                    throw new RuntimeException('Noch kein Messwert empfangen');
                }
                if ($maxAge > 0 && time() - $updated > $maxAge * 60) {
                    throw new RuntimeException('Wert zu alt');
                }
                $dutyText = 'Duty Cycle: ' . round($raw, 1) . ' %';
                $blocked = $this->ReadAttributeBoolean('DutyBlocked');
                if ($raw >= $block) {
                    $blocked = true;
                } elseif ($raw < $resume) {
                    $blocked = false;
                }
                if ($blocked !== $this->ReadAttributeBoolean('DutyBlocked')) {
                    $this->WriteAttributeBoolean('DutyBlocked', $blocked);
                }
                if ($blocked) {
                    $reasons[] = 'Duty Cycle hoch (Freigabe unter ' . $resume . ' %)';
                }
            } catch (Throwable $e) {
                $dutyText = 'Duty Cycle nicht verfügbar';
                $reasons[] = 'Messwert ungültig: ' . $e->getMessage();
            }
        }
        $reason = implode('; ', $reasons);
        $state = ($reason === '' ? 'Freigegeben' : 'Gesperrt: ' . $reason) .
            ' | ' . $dutyText . ' | ' . $attempts . '/' . $max . ' Versuche (60 min)';
        if ($this->GetValue('AttemptsLastHour') !== $attempts) {
            $this->SetValue('AttemptsLastHour', $attempts);
        }
        if ($this->GetValue('GuardBlocked') !== ($reason !== '')) {
            $this->SetValue('GuardBlocked', $reason !== '');
        }
        if ($this->GetValue('GuardState') !== $state) {
            $this->SetValue('GuardState', $state);
            $this->SendDebug('Funkschutz', $state, 0);
        }
        return $reason;
    }

    private function SendDelayMs(): int
    {
        $gapRemaining = max(0, $this->Gap() - (time() - $this->ReadAttributeInteger('LastAttempt')));
        $buttonRemaining = max(0.0, $this->ReadAttributeFloat('ButtonQuietUntil') - microtime(true));
        return (int) ceil(max($gapRemaining, $buttonRemaining) * 1000);
    }

    private function Gap(): int
    {
        return max(5, $this->ReadPropertyInteger('GapSeconds'));
    }

    private function Locked(callable $fn)
    {
        $key = 'HEPM_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($key, 5000)) {
            $this->SendDebug('Sperre', 'Beschäftigt', 0);
            return null;
        }
        try {
            return $fn();
        } catch (Throwable $e) {
            $this->Status('Fehler: ' . $e->getMessage());
            return null;
        } finally {
            IPS_SemaphoreLeave($key);
        }
    }

    private function DefaultLines(): array
    {
        $rows = [];
        foreach ([[1,1,'ePaper Test',7],[1,2,'Seite 1',0],[1,3,'Manuell',0],[2,1,'Information',7],[2,2,'Seite 2',0],[2,3,'Test OK',6]] as $v) {
            $rows[] = ['Page'=>$v[0], 'Line'=>$v[1], 'Text'=>$v[2], 'VariableID'=>0, 'Format'=>'raw', 'Suffix'=>'', 'Icon'=>$v[3], 'Delta'=>0];
        }
        return $rows;
    }

    private function TargetValid(): bool
    {
        $id = $this->ReadPropertyInteger('DisplayID');
        if ($id <= 0 || !IPS_InstanceExists($id)) {
            return false;
        }
        // Use the stable module GUID, not the name (which varies across versions).
        // The actual function call is checked at transmission, where errors are caught.
        $instance = IPS_GetInstance($id);
        return strcasecmp((string) ($instance['ModuleInfo']['ModuleID'] ?? ''), '{E64ED916-FA6C-45B2-B8E3-EDC3191BC4C0}') === 0;
    }

    private function ButtonMap(): array
    {
        $map = [];
        foreach (self::BUTTONS as $key) {
            $id = $this->ReadPropertyInteger($key . 'ID');
            $action = $this->ReadPropertyString($key . 'Action');
            if ($id === 0) {
                continue;
            }
            if (!IPS_VariableExists($id) || IPS_GetVariable($id)['VariableType'] !== 0 || isset($map[$id])) {
                throw new RuntimeException('Tastervariable fehlt, ist nicht Boolean oder mehrfach zugeordnet: ' . $key);
            }
            if (!in_array($action, ['none', 'refresh', 'next', 'previous', 'home'], true)) {
                throw new RuntimeException('Ungültige Tasteraktion: ' . $key);
            }
            // Prevent accidentally subscribing to values written by this module.
            if (IPS_GetParent($id) === $this->InstanceID) {
                throw new RuntimeException('Eigene Statusvariable kann kein Taster sein.');
            }
            $map[$id] = $action;
        }
        return $map;
    }

    private function Pages(): array
    {
        $rows = json_decode($this->ReadPropertyString('Lines'), true);
        if (!is_array($rows) || count($rows) === 0 || count($rows) > 60) {
            throw new RuntimeException('Bitte 1 bis 60 Anzeigezeilen konfigurieren.');
        }
        $pages = [];
        foreach ($rows as $row) {
            $page = (int) ($row['Page'] ?? 0);
            $line = (int) ($row['Line'] ?? 0);
            $icon = (int) ($row['Icon'] ?? 0);
            $format = (string) ($row['Format'] ?? 'raw');
            $delta = (float) ($row['Delta'] ?? 0);
            if ($page < 1 || $page > 20 || $line < 1 || $line > 3 || $icon < 0 || $icon > 9 || $delta < 0 || isset($pages[$page][$line])) {
                throw new RuntimeException('Ungültige oder doppelte Zeile: Seite ' . $page . ', Zeile ' . $line);
            }
            if (!in_array($format, ['raw', 'profile', '0', '1', '2'], true)) {
                throw new RuntimeException('Ungültiges Zahlenformat.');
            }
            $vid = (int) ($row['VariableID'] ?? 0);
            if ($vid > 0 && IPS_VariableExists($vid) && IPS_GetParent($vid) === $this->InstanceID) {
                throw new RuntimeException('Eigene Statusvariablen nicht als Anzeigequelle verwenden.');
            }
            $pages[$page][$line] = $row;
        }
        ksort($pages, SORT_NUMERIC);
        return $pages;
    }

    private function SelectedPage(array $pages): int
    {
        $page = $this->GetValue('Page');
        return isset($pages[$page]) ? $page : (int) array_key_first($pages);
    }

    private function Render(array $pages, int $page): array
    {
        if (!isset($pages[$page])) {
            $page = (int) array_key_first($pages);
        }
        $payload = [];
        $meta = [];
        $preview = [];
        for ($i = 1; $i <= 3; $i++) {
            $row = $pages[$page][$i] ?? [];
            $vid = (int) ($row['VariableID'] ?? 0);
            $format = (string) ($row['Format'] ?? 'raw');
            $numeric = null;
            $valueText = '';
            if ($vid > 0) {
                if (!IPS_VariableExists($vid)) {
                    $valueText = '?';
                } else {
                    $raw = GetValue($vid);
                    if (is_int($raw) || is_float($raw)) {
                        $numeric = (float) $raw;
                    }
                    if ($format === 'profile') {
                        $valueText = (string) GetValueFormatted($vid);
                    } elseif (in_array($format, ['0','1','2'], true) && $numeric !== null) {
                        $valueText = number_format($numeric, (int) $format, ',', '');
                    } elseif (is_bool($raw)) {
                        $valueText = $raw ? 'An' : 'Aus';
                    } elseif (is_float($raw)) {
                        $valueText = str_replace('.', ',', (string) $raw);
                    } else {
                        $valueText = (string) $raw;
                    }
                }
            }
            $full = (string) ($row['Text'] ?? '') . $valueText . (string) ($row['Suffix'] ?? '');
            // HME handles umlauts and colon. Use plain C instead of unsupported degree symbol.
            $full = str_replace(['°', "\r", "\n", "\t"], ['', ' ', ' ', ' '], $full);
            $full = preg_replace('/[^a-zA-Z0-9äöüÄÖÜß .,:%+\-\/!?#()=]/u', '?', $full) ?? '?';
            $full = trim($full);
            $chars = preg_split('//u', $full, -1, PREG_SPLIT_NO_EMPTY) ?: [];
            $text = implode('', array_slice($chars, 0, 12));
            $cut = count($chars) > 12;
            // Literal XXX is reserved by FW >= 1.1. Do not silently interpret it as a user message.
            if (strcasecmp($text, 'XXX') === 0) {
                $text = 'XXX?';
            }
            $icon = (int) ($row['Icon'] ?? 0);
            if ($text === '') {
                $icon = 0;
            }
            $wireText = $text === '' && $this->ReadPropertyBoolean('ExplicitClear') ? 'XXX' : $text;
            $payload[] = ['text'=>$wireText, 'icon'=>$icon];
            $preview[] = ['text'=>$text, 'icon'=>$icon, 'cut'=>$cut];
            $meta[] = [
                'source'=>$vid,
                'numeric'=>$numeric,
                'delta'=>(float) ($row['Delta'] ?? 0),
                'format'=>$format,
                'prefix'=>(string) ($row['Text'] ?? ''),
                'suffix'=>(string) ($row['Suffix'] ?? '')
            ];
        }
        return ['target'=>$this->ReadPropertyInteger('DisplayID'), 'page'=>$page, 'payload'=>$payload, 'meta'=>$meta, 'preview'=>$preview];
    }

    private function LastSnapshot(): array
    {
        return json_decode($this->ReadAttributeString('LastSnapshot'), true) ?: [];
    }

    private function SamePayload(array $last, array $new): bool
    {
        return ($last['target'] ?? 0) === $new['target'] && ($last['payload'] ?? null) === $new['payload'];
    }

    private function RelevantChange(array $new): bool
    {
        $last = $this->LastSnapshot();
        if ($this->SamePayload($last, $new)) {
            return false;
        }
        if (($last['target'] ?? 0) !== $new['target'] || ($last['page'] ?? 0) !== $new['page']) {
            return true;
        }
        for ($i = 0; $i < 3; $i++) {
            if (($last['payload'][$i] ?? null) === $new['payload'][$i]) {
                continue;
            }
            $before = $last['meta'][$i] ?? [];
            $after = $new['meta'][$i];
            // Only suppress changes when the configured source and presentation remain identical.
            $sameConfig = true;
            foreach (['source','format','prefix','suffix'] as $key) {
                if (($before[$key] ?? null) !== $after[$key]) {
                    $sameConfig = false;
                }
            }
            if ($sameConfig &&
                ($last['payload'][$i]['icon'] ?? -1) === $new['payload'][$i]['icon'] &&
                $after['delta'] > 0 &&
                is_numeric($before['numeric'] ?? null) &&
                is_numeric($after['numeric']) &&
                abs((float) $after['numeric'] - (float) $before['numeric']) + 0.000000001 < $after['delta']) {
                continue;
            }
            return true;
        }
        return false;
    }

    private function PreviewText(array $candidate): string
    {
        $lines = ['Seite ' . $candidate['page']];
        foreach ($candidate['preview'] as $i => $line) {
            $lines[] = ($i + 1) . ': ' . ($line['text'] === '' ? '(leer)' : $line['text']) .
                ($line['icon'] > 0 ? ' [Symbol ' . $line['icon'] . ']' : '') .
                ($line['cut'] ? ' [auf 12 Zeichen gekürzt]' : '');
        }
        return implode("\n", $lines);
    }

    private function UpdatePreview(array $pages, int $page): string
    {
        $text = $this->PreviewText($this->Render($pages, $page));
        $this->SetValue('Rendered', $text);
        return $text;
    }

    private function Status(string $text): void
    {
        $this->SetValue('LastStatus', $text);
        $this->SendDebug('Status', $text, 0);
    }
}
