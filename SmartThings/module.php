<?php

declare(strict_types=1);

require_once __DIR__ . '/../libs/SmartThingsClient.php';

class SmartThings extends IPSModuleStrict
{
    private const STATUS_MISSING_CREDENTIALS = 200;
    private const STATUS_LOGIN_FAILED = 201;
    private const STATUS_NOT_SIGNED_IN = 202;
    private const STATUS_COMMUNICATION_ERROR = 203;

    private const DUMMY_MODULE = '{485D0419-BE97-4548-AA9C-C083EB82E61E}';
    private const CONNECT_CONTROL = '{9486D575-BE8C-4ED8-B5B5-20930E26DE6F}';
    private const WEBHOOK_CONTROL = '{015A6EB8-D6E5-4B93-B496-0D3F77AE9FE1}';
    private const HOOK = '/hook/smartthings';

    /**
     * Writable attributes: "capability.attribute" => [capability, command mode].
     * @var array<string, array{0:string, 1:string}>
     */
    private const WRITABLE = [
        'switch.switch'                              => ['switch', 'onoff'],
        'switchLevel.level'                          => ['switchLevel', 'setLevel'],
        'audioVolume.volume'                         => ['audioVolume', 'setVolume'],
        'audioMute.mute'                             => ['audioMute', 'mute'],
        'thermostatCoolingSetpoint.coolingSetpoint'  => ['thermostatCoolingSetpoint', 'setCoolingSetpoint'],
        'airConditionerMode.airConditionerMode'      => ['airConditionerMode', 'setAirConditionerMode'],
        'airConditionerFanMode.fanMode'              => ['airConditionerFanMode', 'setFanMode'],
        'mediaPlayback.playbackStatus'               => ['mediaPlayback', 'playback'],
        'samsungvd.mediaInputSource.inputSource'     => ['samsungvd.mediaInputSource', 'setInputSource'],
        'mediaInputSource.inputSource'               => ['mediaInputSource', 'setInputSource'],
        'tvChannel.tvChannel'                        => ['tvChannel', 'setTvChannel'],
    ];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyBoolean('Active', false);
        $this->RegisterPropertyString('ClientID', '');
        $this->RegisterPropertyString('ClientSecret', '');
        $this->RegisterPropertyString('PAT', '');
        $this->RegisterPropertyInteger('UpdateInterval', 60);
        $this->RegisterPropertyBoolean('ReadOnly', false);

        $this->RegisterAttributeString('AccessToken', '');
        $this->RegisterAttributeString('RefreshToken', '');
        $this->RegisterAttributeInteger('TokenExpiresAt', 0);
        $this->RegisterAttributeString('AccountFingerprint', '');
        $this->RegisterAttributeString('VariableMap', '{}');
        $this->RegisterAttributeInteger('FailureCount', 0);

        $this->RegisterTimer('UpdateTimer', 0, "SMWST_Update(\$_IPS['TARGET']);");
        $this->RegisterMessage(0, IPS_KERNELMESSAGE);

        $this->RegisterVariableBoolean('Online', $this->Translate('Online'), '~Switch', 10);
        $this->RegisterVariableInteger('LastUpdate', $this->Translate('Last update'), '~UnixTimestamp', 20);
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }
        $this->ensureWebhook();

        $fingerprint = hash('sha256', trim($this->ReadPropertyString('ClientID')) . '|' . trim($this->ReadPropertyString('PAT')));
        if ($this->ReadAttributeString('AccountFingerprint') !== $fingerprint) {
            $this->clearSession();
            $this->WriteAttributeString('AccountFingerprint', $fingerprint);
        }

        if (!$this->ReadPropertyBoolean('Active')) {
            $this->SetTimerInterval('UpdateTimer', 0);
            $this->SetStatus(IS_INACTIVE);
            return;
        }

        $hasApp = trim($this->ReadPropertyString('ClientID')) !== '' && $this->ReadPropertyString('ClientSecret') !== '';
        $hasPat = trim($this->ReadPropertyString('PAT')) !== '';
        if (!$hasApp && !$hasPat) {
            $this->SetTimerInterval('UpdateTimer', 0);
            $this->SetStatus(self::STATUS_MISSING_CREDENTIALS);
            return;
        }
        if (!$hasPat && $this->ReadAttributeString('RefreshToken') === '') {
            $this->SetTimerInterval('UpdateTimer', 0);
            $this->SetStatus(self::STATUS_NOT_SIGNED_IN);
            return;
        }

        $this->SetTimerInterval('UpdateTimer', $this->getConfiguredInterval() * 1000);
        $this->Update();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELMESSAGE && $Data[0] === KR_READY) {
            $this->ApplyChanges();
        }
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        if ($this->ReadPropertyBoolean('ReadOnly')) {
            return;
        }
        $map = $this->readMap();
        if (!isset($map[$Ident]) || !isset(self::WRITABLE[$map[$Ident]['k']])) {
            throw new InvalidArgumentException('Unknown action ident');
        }
        [$capability, $mode] = self::WRITABLE[$map[$Ident]['k']];
        $arguments = [];
        switch ($mode) {
            case 'onoff':
                $command = $Value ? 'on' : 'off';
                break;
            case 'mute':
                $command = $Value ? 'mute' : 'unmute';
                break;
            case 'playback':
                $command = (string) $Value;
                if (!in_array($command, ['play', 'pause', 'stop'], true)) {
                    throw new InvalidArgumentException('Unsupported playback command');
                }
                break;
            default:
                $command = $mode;
                $arguments = [$Value];
        }

        try {
            $client = $this->createClient();
            $client->sendCommand($map[$Ident]['d'], $capability, $command, $arguments);
            $this->saveSession($client);
        } catch (Throwable $exception) {
            $this->SendDebug('Command failed', $exception->getMessage(), 0);
            $this->setFailureStatus($exception);
            return;
        }
        IPS_Sleep(1500);
        $this->Update();
    }

    public function Update(): bool
    {
        if (!$this->ReadPropertyBoolean('Active')) {
            return false;
        }

        try {
            $client = $this->createClient();
            $devices = $client->getDevices();
            $map = $this->readMap();
            foreach ($devices as $device) {
                $deviceID = (string) ($device['deviceId'] ?? '');
                if ($deviceID === '') {
                    continue;
                }
                $status = $client->getStatus($deviceID);
                $parent = (string) ($device['label'] ?? $device['name'] ?? $this->Translate('Device'));
                foreach (($status['components']['main'] ?? []) as $capability => $attributes) {
                    if (!is_array($attributes)) {
                        continue;
                    }
                    foreach ($attributes as $attribute => $data) {
                        if (is_array($data) && array_key_exists('value', $data)) {
                            $this->writeValue($map, $parent, $deviceID, (string) $capability, (string) $attribute, $data);
                        }
                    }
                }
            }
            $this->WriteAttributeString('VariableMap', json_encode($map));
            $this->saveSession($client);
            $this->SetValue('Online', true);
            $this->SetValue('LastUpdate', time());
            $this->WriteAttributeInteger('FailureCount', 0);
            $this->SetStatus(IS_ACTIVE);
            $this->SetTimerInterval('UpdateTimer', $this->getConfiguredInterval() * 1000);
            return true;
        } catch (Throwable $exception) {
            $this->SetValue('Online', false);
            $this->setFailureStatus($exception);
            $this->increaseBackoff();
            $this->SendDebug('Update failed', $exception->getMessage(), 0);
            return false;
        }
    }

    public function TestConnection(): string
    {
        try {
            $client = $this->createClient();
            $devices = $client->getDevices();
            $this->saveSession($client);
            if (count($devices) === 0) {
                return $this->Translate('Connection successful, but no devices were found.');
            }
            $lines = [$this->Translate('Connection successful. Found devices:')];
            foreach ($devices as $device) {
                $lines[] = sprintf(
                    '%s | %s',
                    (string) ($device['label'] ?? $device['name'] ?? 'Device'),
                    (string) ($device['deviceTypeName'] ?? $device['name'] ?? '')
                );
            }
            return implode("\n", $lines);
        } catch (Throwable $exception) {
            $this->SendDebug('Connection test failed', $exception->getMessage(), 0);
            return $this->Translate('Connection test failed: ') . $exception->getMessage();
        }
    }

    public function GetRedirectURI(): string
    {
        $ids = IPS_GetInstanceListByModuleID(self::CONNECT_CONTROL);
        if (count($ids) === 0) {
            return $this->Translate('Symcon Connect is not set up.');
        }
        $url = CC_GetUrl($ids[0]);
        if (!is_string($url) || $url === '') {
            return $this->Translate('Symcon Connect returned no address.');
        }
        return rtrim($url, '/') . self::HOOK;
    }

    public function GetAuthURL(): string
    {
        $clientID = trim($this->ReadPropertyString('ClientID'));
        if ($clientID === '') {
            return $this->Translate('Enter the client ID first and apply the changes.');
        }
        return SmartThingsClient::authorizeUrl($clientID, $this->GetRedirectURI(), 'symcon' . $this->InstanceID);
    }

    protected function ProcessHookData(): void
    {
        $code = (string) ($_GET['code'] ?? '');
        if ($code === '') {
            echo $this->Translate('No code received.');
            return;
        }
        try {
            $client = $this->createClient();
            $client->exchangeCode($code, $this->GetRedirectURI());
            $this->saveSession($client);
            echo $this->Translate('Login successful. You can close this window.');
            $this->ApplyChanges();
        } catch (Throwable $exception) {
            $this->SendDebug('Login failed', $exception->getMessage(), 0);
            echo $this->Translate('Login failed. See the messages in IP-Symcon.');
        }
    }

    private function createClient(): SmartThingsClient
    {
        return new SmartThingsClient(
            $this->ReadPropertyString('ClientID'),
            $this->ReadPropertyString('ClientSecret'),
            $this->ReadPropertyString('PAT'),
            $this->ReadAttributeString('AccessToken'),
            $this->ReadAttributeString('RefreshToken'),
            $this->ReadAttributeInteger('TokenExpiresAt')
        );
    }

    private function saveSession(SmartThingsClient $client): void
    {
        $this->WriteAttributeString('AccessToken', $client->getAccessToken());
        $this->WriteAttributeString('RefreshToken', $client->getRefreshToken());
        $this->WriteAttributeInteger('TokenExpiresAt', $client->getExpiresAt());
    }

    private function clearSession(): void
    {
        $this->WriteAttributeString('AccessToken', '');
        $this->WriteAttributeString('RefreshToken', '');
        $this->WriteAttributeInteger('TokenExpiresAt', 0);
    }

    /** @return array<string, array{d:string, k:string}> */
    private function readMap(): array
    {
        $map = json_decode($this->ReadAttributeString('VariableMap'), true);
        return is_array($map) ? $map : [];
    }

    /** @param array<string, mixed> $device */
    private function deviceInstance(array $device): int
    {
        $ident = 'dev' . substr(md5((string) $device['deviceId']), 0, 10);
        $id = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($id === false) {
            $id = IPS_CreateInstance(self::DUMMY_MODULE);
            IPS_SetParent($id, $this->InstanceID);
            IPS_SetIdent($id, $ident);
        }
        $name = (string) ($device['label'] ?? $device['name'] ?? $this->Translate('Device'));
        if (IPS_GetName($id) !== $name) {
            IPS_SetName($id, $name);
        }
        return $id;
    }

    /**
     * @param array<string, array{d:string, k:string}> $map
     * @param array<string, mixed> $data
     */
    private function writeValue(array &$map, string $deviceName, string $deviceID, string $capability, string $attribute, array $data): void
    {
        $value = $data['value'];
        if ($value === null || is_array($value)) {
            return;
        }
        $key = $capability . '.' . $attribute;
        $ident = 'v' . substr(md5($deviceID), 0, 8) . '_' . preg_replace('/[^A-Za-z0-9]/', '_', $capability . '_' . $attribute);

        if ($key === 'switch.switch') {
            $type = VARIABLETYPE_BOOLEAN;
            $value = ($value === 'on');
        } elseif ($key === 'audioMute.mute') {
            $type = VARIABLETYPE_BOOLEAN;
            $value = ($value === 'muted');
        } elseif (is_bool($value)) {
            $type = VARIABLETYPE_BOOLEAN;
        } elseif (is_int($value)) {
            $type = VARIABLETYPE_INTEGER;
        } elseif (is_float($value)) {
            $type = VARIABLETYPE_FLOAT;
        } else {
            $type = VARIABLETYPE_STRING;
            $value = (string) $value;
        }

        $variableID = @IPS_GetObjectIDByIdent($ident, $this->InstanceID);
        if ($variableID === false) {
            $variableID = IPS_CreateVariable($type);
            IPS_SetParent($variableID, $this->InstanceID);
            IPS_SetIdent($variableID, $ident);
            IPS_SetName($variableID, $deviceName . ' - ' . $this->prettyName($capability, $attribute));
            $profile = $this->profileFor($key, (string) ($data['unit'] ?? ''));
            if ($profile !== '' && IPS_VariableProfileExists($profile)) {
                IPS_SetVariableCustomProfile($variableID, $profile);
            }
            if (isset(self::WRITABLE[$key]) && !$this->ReadPropertyBoolean('ReadOnly')) {
                $this->EnableAction($ident);
            }
        } elseif (IPS_GetVariable($variableID)['VariableType'] !== $type) {
            return;
        }
        $map[$ident] = ['d' => $deviceID, 'k' => $key];
        if (GetValue($variableID) !== $value) {
            SetValue($variableID, $value);
        }
    }

    private function prettyName(string $capability, string $attribute): string
    {
        $clean = static fn(string $s): string => ucfirst(strtolower(trim(preg_replace(
            '/(?<!^)([A-Z])/',
            ' $1',
            str_replace(['samsungvd.', 'samsungce.', 'custom.'], '', $s)
        ))));
        return $capability === $attribute ? $clean($attribute) : $clean($capability) . ' - ' . strtolower($clean($attribute));
    }

    private function profileFor(string $key, string $unit): string
    {
        $byKey = [
            'switch.switch'                        => '~Switch',
            'battery.battery'                      => '~Battery.100',
            'relativeHumidityMeasurement.humidity' => '~Humidity',
            'audioVolume.volume'                   => '~Intensity.100',
            'switchLevel.level'                    => '~Intensity.100',
        ];
        if (isset($byKey[$key])) {
            return $byKey[$key];
        }
        return match ($unit) {
            'C'   => '~Temperature',
            'W'   => '~Watt.3680',
            'kWh' => '~Electricity',
            '%'   => '~Intensity.100',
            default => ''
        };
    }

    private function setFailureStatus(Throwable $exception): void
    {
        $message = strtolower($exception->getMessage());
        if (str_contains($message, 'credentials are missing')) {
            $this->SetStatus(self::STATUS_MISSING_CREDENTIALS);
        } elseif (str_contains($message, 'login is missing')) {
            $this->SetStatus(self::STATUS_NOT_SIGNED_IN);
        } elseif (str_contains($message, 'login failed')) {
            $this->SetStatus(self::STATUS_LOGIN_FAILED);
        } else {
            $this->SetStatus(self::STATUS_COMMUNICATION_ERROR);
        }
    }

    private function increaseBackoff(): void
    {
        $failures = min(4, $this->ReadAttributeInteger('FailureCount') + 1);
        $this->WriteAttributeInteger('FailureCount', $failures);
        $seconds = min(900, $this->getConfiguredInterval() * (2 ** $failures));
        $this->SetTimerInterval('UpdateTimer', $seconds * 1000);
    }

    private function getConfiguredInterval(): int
    {
        return max(30, min(3600, $this->ReadPropertyInteger('UpdateInterval')));
    }

    private function ensureWebhook(): void
    {
        $ids = IPS_GetInstanceListByModuleID(self::WEBHOOK_CONTROL);
        if (count($ids) === 0) {
            return;
        }
        $hooks = json_decode(IPS_GetProperty($ids[0], 'Hooks'), true);
        $hooks = is_array($hooks) ? $hooks : [];
        foreach ($hooks as $index => $hook) {
            if ($hook['Hook'] === self::HOOK) {
                if ($hook['TargetID'] === $this->InstanceID) {
                    return;
                }
                $hooks[$index]['TargetID'] = $this->InstanceID;
                IPS_SetProperty($ids[0], 'Hooks', json_encode($hooks));
                IPS_ApplyChanges($ids[0]);
                return;
            }
        }
        $hooks[] = ['Hook' => self::HOOK, 'TargetID' => $this->InstanceID];
        IPS_SetProperty($ids[0], 'Hooks', json_encode($hooks));
        IPS_ApplyChanges($ids[0]);
    }
}
