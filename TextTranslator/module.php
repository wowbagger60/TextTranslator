<?php declare(strict_types=1);

require_once __DIR__ . '/../libs/TranslationService.php';

use Cassanis\TextTranslator\TranslationService;

/**
 * TextTranslator – translates the content of string variables into several
 * languages whenever it changes, using the Claude API or DeepL.
 *
 * The translations are written to string variables below the source variable:
 * one per language (ident = language code) or a single one with all languages
 * as JSON (ident "translated"). The info field of the source variable serves
 * as context for the translation service.
 *
 * Every translation is kept in an archive (hidden media object below the
 * instance). A text that was translated before is taken from there.
 *
 * A source variable is due when its text or the set of languages differs from
 * the state of its last translation (attribute "Done"). Requests to the service
 * run in a timer, never inside the script that changed the variable.
 */
class TextTranslator extends IPSModuleStrict
{
    private const JSON_IDENT = 'translated';
    private const ARCHIVE_IDENT = 'Archive';
    private const ARCHIVE_VERSION = 1;
    // Upper limit in bytes, whatever the number of texts: the archive is decoded in memory.
    private const ARCHIVE_BYTES = 4000000;
    private const MEDIATYPE_DOCUMENT = 5;
    private const LOCK_TIMEOUT = 5000;
    private const RETRY_MINUTES = 15;

    // Result status of the script functions.
    private const ST_OK = 0;
    private const ST_CONFIG = 1;
    private const ST_BUSY = 2;
    private const ST_SERVICE = 3;
    private const ST_PARTIAL = 4;
    private const ST_ARGUMENT = 5;
    private const ST_ARCHIVE = 6;

    // Instance status.
    private const STATUS_VARIABLES = 201;
    private const STATUS_LANGUAGES = 202;
    private const STATUS_NO_KEY = 203;
    private const STATUS_AUTH = 204;
    private const STATUS_ARCHIVE = 205;

    private const DEFAULT_LANGUAGES = [
        ['Code' => 'de', 'Name' => 'German', 'DeepL' => 'DE'],
        ['Code' => 'fr', 'Name' => 'French', 'DeepL' => 'FR'],
        ['Code' => 'en', 'Name' => 'English', 'DeepL' => 'EN-GB']
    ];

    public function Create(): void
    {
        parent::Create();

        $this->RegisterPropertyString('Provider', 'claude');
        $this->RegisterPropertyString('ClaudeKey', '');
        $this->RegisterPropertyString('Model', TranslationService::MODELS[0]);
        $this->RegisterPropertyString('Instructions', '');
        $this->RegisterPropertyString('DeepLKey', '');
        $this->RegisterPropertyString('Formality', 'default');
        $this->RegisterPropertyString('Languages', (string)json_encode(self::DEFAULT_LANGUAGES));
        $this->RegisterPropertyString('SourceLanguage', 'de');
        $this->RegisterPropertyString('Variables', '[]');
        $this->RegisterPropertyBoolean('SeparateVariables', true);
        $this->RegisterPropertyInteger('Delay', 1);
        $this->RegisterPropertyInteger('ArchiveLimit', 2000);

        $this->RegisterAttributeString('Done', '{}');      // {source variable: fingerprint of the last translation}
        $this->RegisterAttributeString('Created', '[]');   // IDs of the variables created by this instance
        $this->RegisterAttributeBoolean('AuthFailed', false);
        $this->RegisterAttributeString('ConfigError', '');

        $this->RegisterVariableInteger('LastRun', $this->Translate('Last translation'), '~UnixTimestamp', 1);
        $this->RegisterVariableString('LastError', $this->Translate('Last error'), '', 2);

        $this->RegisterTimer('Run', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Run\', \'\');');
        $this->RegisterTimer('Retry', 0, 'IPS_RequestAction($_IPS[\'TARGET\'], \'Run\', \'\');');
    }

    public function ApplyChanges(): void
    {
        parent::ApplyChanges();

        $this->SetTimerInterval('Run', 0);
        $this->SetTimerInterval('Retry', 0);

        // Other objects are only complete once the kernel is ready.
        $this->RegisterMessage(0, IPS_KERNELSTARTED);
        if (IPS_GetKernelRunlevel() !== KR_READY) {
            return;
        }

        $this->WriteAttributeBoolean('AuthFailed', false);
        foreach ($this->GetMessageList() as $Sender => $Messages) {
            if ((int)$Sender > 0 && in_array(VM_UPDATE, $Messages, true)) {
                $this->UnregisterMessage((int)$Sender, VM_UPDATE);
            }
        }
        foreach ($this->GetReferenceList() as $Reference) {
            $this->UnregisterReference($Reference);
        }

        [$Config, $Status, $Error] = $this->LoadConfig();
        $this->WriteAttributeString('ConfigError', $Error);
        if ($Config === null) {
            $this->SetStatus($Status);
            $this->SendDebug('Configuration', $Error, 0);
            return;
        }
        foreach ($Config['sources'] as $Source) {
            $this->RegisterMessage($Source, VM_UPDATE);
            $this->RegisterReference($Source);
        }

        // Forget variables that are no longer configured.
        $Ready = $this->WithDataLock(function () use ($Config): bool {
            $Done = $this->ReadMap('Done');
            $this->WriteAttributeString('Done', (string)json_encode((object)array_intersect_key($Done, array_flip($Config['sources']))));
            return $this->ReadArchive() !== null;
        });
        if ($Ready === false) {
            $this->SetStatus(self::STATUS_ARCHIVE);
            return;
        }
        $this->RegisterReference($this->ArchiveID());
        $this->SetStatus(IS_ACTIVE);

        // Catch up on changes made while the instance was not running, and on new languages.
        $this->Schedule();
    }

    public function MessageSink(int $TimeStamp, int $SenderID, int $Message, array $Data): void
    {
        if ($Message === IPS_KERNELSTARTED) {
            $this->ApplyChanges();
            return;
        }
        // $Data[1]: the value has changed (and was not only written again).
        if ($Message !== VM_UPDATE || !($Data[1] ?? true)) {
            return;
        }
        [$Config] = $this->LoadConfig();
        if ($Config === null || !in_array($SenderID, $Config['sources'], true)) {
            return;
        }
        // Known texts are written at once; everything else is left to the timer.
        $Complete = $this->WithDataLock(function () use ($Config, $SenderID): bool {
            $Archive = $this->ReadArchive();
            if ($Archive === null) {
                return false;
            }
            $Touched = false;
            $Job = $this->Job($Config, $SenderID, $Archive, $Touched);
            if (count($Job['missing']) > 0) {
                return false;
            }
            $Written = $this->Finish($Config, $Job) === '';
            if ($Touched) {
                $this->WriteArchive($Archive);
            }
            return $Written;
        });
        if ($Complete !== true) {
            $this->Schedule();
        }
    }

    public function GetConfigurationForm(): string
    {
        $Form = json_decode((string)file_get_contents(__DIR__ . '/form.json'), true);

        // The source language is chosen from the configured languages.
        $Options = [];
        foreach ($this->ReadList('Languages') as $Language) {
            $Code = trim((string)($Language['Code'] ?? ''));
            $Options[] = ['caption' => $Code . ' – ' . ($Language['Name'] ?? ''), 'value' => $Code];
        }
        if (!in_array($this->ReadPropertyString('SourceLanguage'), array_column($Options, 'value'), true)) {
            $Options[] = ['caption' => '–', 'value' => $this->ReadPropertyString('SourceLanguage')];
        }
        foreach ($Form['elements'] as &$Element) {
            if (($Element['name'] ?? '') === 'SourceLanguage') {
                $Element['options'] = $Options;
            }
        }
        unset($Element);

        $Error = $this->ReadAttributeString('ConfigError');
        if ($Error !== '') {
            array_unshift($Form['elements'], ['type' => 'Label', 'caption' => '⚠ ' . $Error, 'bold' => true]);
        }
        return (string)json_encode($Form);
    }

    public function RequestAction(string $Ident, mixed $Value): void
    {
        switch ($Ident) {
            case 'Run':
                $this->SetTimerInterval('Run', 0);
                $this->SetTimerInterval('Retry', 0);
                if ($this->Run(false)['Status'] === self::ST_BUSY) {
                    $this->Schedule();
                }
                break;
            default:
                throw new Exception('Invalid Ident: ' . $Ident);
        }
    }

    // ---------------------------------------------------------------------
    // Public API
    // ---------------------------------------------------------------------

    /**
     * Translates all configured variables now (synchronously), whether they have
     * changed or not. Texts in the archive are not sent to the service again.
     * Result: Status, Message, Variables (written), Requested (translations made by the service).
     */
    public function TranslateAll(): array
    {
        $this->SetTimerInterval('Run', 0);
        return $this->Run(true);
    }

    /**
     * Translates a single text from the source language into $Target, using the
     * archive. $Context explains the text to the service and may be empty.
     * Result: Status, Message, Text.
     */
    public function TranslateText(string $Text, string $Target, string $Context): array
    {
        [$Config, , $Error] = $this->LoadConfig(false);
        if ($Config === null) {
            return $this->Result(self::ST_CONFIG, $Error, ['Text' => '']);
        }
        $Code = '';
        foreach ($Config['targets'] as $Candidate) {
            if (strcasecmp($Candidate, trim($Target)) === 0) {
                $Code = $Candidate;
            }
        }
        if ($Code === '') {
            return $this->Result(self::ST_ARGUMENT, sprintf($this->Translate('Unknown target language %s.'), $Target), ['Text' => '']);
        }
        if (trim($Text) === '') {
            return $this->Result(self::ST_OK, '', ['Text' => '']);
        }
        $Context = trim($Context);
        $Key = $this->Key($Config, $Text, $Context);
        $Archive = $this->WithDataLock(fn(): ?array => $this->ReadArchive());
        if ($Archive === null) {
            return $this->Result(self::ST_ARCHIVE, $this->Translate('The archive cannot be read.'), ['Text' => '']);
        }
        if (isset($Archive[$Key]['t'][$Code])) {
            return $this->Result(self::ST_OK, '', ['Text' => $Archive[$Key]['t'][$Code]]);
        }
        $Answer = $this->Service($Config)->Translate([['text' => $Text, 'target' => $Code, 'context' => $Context]]);
        if (!isset($Answer['texts'][0])) {
            return $this->Result(self::ST_SERVICE, $this->Errors($Answer['errors']), ['Text' => '']);
        }
        $this->WithDataLock(function () use ($Key, $Text, $Code, $Answer): void {
            $Archive = $this->ReadArchive();
            if ($Archive !== null) {
                $this->Remember($Archive, $Key, $Text, [$Code => $Answer['texts'][0]]);
                $this->WriteArchive($Archive);
            }
        });
        return $this->Result(self::ST_OK, '', ['Text' => $Answer['texts'][0]]);
    }

    /** Checks the API key of the selected service. Result: Status, Message. */
    public function TestConnection(): array
    {
        if ($this->ServiceKey() === '') {
            return $this->Result(self::ST_CONFIG, $this->Translate('No API key entered.'));
        }
        $Test = $this->Service([])->Test();
        return $this->Result($Test['ok'] ? self::ST_OK : self::ST_SERVICE, $this->Errors([$Test['message']]));
    }

    /** Number of texts in the archive and its size in bytes. Result: Status, Message, Texts, Bytes. */
    public function GetArchiveInfo(): array
    {
        $Info = $this->WithDataLock(function (): ?array {
            $Archive = $this->ReadArchive();
            return $Archive === null ? null : [count($Archive), strlen($this->EncodeArchive($Archive))];
        });
        if ($Info === null) {
            return $this->Result(self::ST_ARCHIVE, $this->Translate('The archive cannot be read.'), ['Texts' => 0, 'Bytes' => 0]);
        }
        return $this->Result(
            self::ST_OK,
            sprintf($this->Translate('%d texts in the archive, %d KB.'), $Info[0], (int)ceil($Info[1] / 1024)),
            ['Texts' => $Info[0], 'Bytes' => $Info[1]]
        );
    }

    /** Deletes all archived translations. The variables keep their content. Result: Status, Message. */
    public function ClearArchive(): array
    {
        $Cleared = $this->WithDataLock(fn(): bool => $this->WriteArchive([]));
        if ($Cleared !== true) {
            return $this->Result(self::ST_ARCHIVE, $this->Translate('The archive cannot be written.'));
        }
        if ($this->GetStatus() === self::STATUS_ARCHIVE) {
            $this->ApplyChanges();
        }
        return $this->Result(self::ST_OK, $this->Translate('The archive is empty.'));
    }

    /**
     * Deletes translation variables created by this instance that no longer match
     * the configuration. Variables with a link, an event or objects below them are kept.
     * Result: Status, Message, Deleted, Kept.
     */
    public function CleanUp(): array
    {
        [$Config, , $Error] = $this->LoadConfig(false);
        if ($Config === null) {
            return $this->Result(self::ST_CONFIG, $Error, ['Deleted' => 0, 'Kept' => 0]);
        }
        $Counts = $this->WithDataLock(function () use ($Config): array {
            $Linked = array_map(static fn(int $ID): int => (int)IPS_GetLink($ID)['TargetID'], IPS_GetLinkList());
            $Triggers = array_map(static fn(int $ID): int => (int)IPS_GetEvent($ID)['TriggerVariableID'], IPS_GetEventList());
            $Idents = $this->TargetIdents($Config);
            $Deleted = 0;
            $Kept = 0;
            $Left = [];
            foreach ($this->ReadMap('Created') as $ID) {
                if (!IPS_VariableExists($ID)) {
                    continue;
                }
                $Object = IPS_GetObject($ID);
                if (in_array($Object['ParentID'], $Config['sources'], true) && in_array($Object['ObjectIdent'], $Idents, true)) {
                    $Left[] = $ID;
                } elseif ($Object['HasChildren'] || in_array($ID, $Linked, true) || in_array($ID, $Triggers, true) || !IPS_DeleteVariable($ID)) {
                    $Left[] = $ID;
                    $Kept++;
                } else {
                    $Deleted++;
                }
            }
            $this->WriteAttributeString('Created', (string)json_encode($Left));
            return [$Deleted, $Kept];
        });
        if ($Counts === null) {
            return $this->Result(self::ST_BUSY, $this->Translate('A translation is already running.'), ['Deleted' => 0, 'Kept' => 0]);
        }
        return $this->Result(
            self::ST_OK,
            sprintf($this->Translate('%d variables deleted, %d kept because they are in use.'), $Counts[0], $Counts[1]),
            ['Deleted' => $Counts[0], 'Kept' => $Counts[1]]
        );
    }

    // ---------------------------------------------------------------------
    // Run
    // ---------------------------------------------------------------------

    private function Schedule(): void
    {
        $this->SetTimerInterval('Run', max(1, $this->ReadPropertyInteger('Delay')) * 1000);
    }

    /**
     * Translates all variables that are due ($All = true: all variables).
     * The data lock is not held during the requests to the service.
     */
    private function Run(bool $All): array
    {
        $None = ['Variables' => 0, 'Requested' => 0];
        $Lock = 'TEXTR_Run_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($Lock, 0)) {
            return $this->Result(self::ST_BUSY, $this->Translate('A translation is already running.'), $None);
        }
        try {
            [$Config, , $Error] = $this->LoadConfig();
            if ($Config === null) {
                return $this->Result(self::ST_CONFIG, $Error, $None);
            }

            // 1. Collect what is due and write what the archive already knows.
            $Errors = [];
            $Variables = 0;
            $Jobs = $this->WithDataLock(function () use ($Config, $All, &$Errors, &$Variables): array|false {
                $Archive = $this->ReadArchive();
                if ($Archive === null) {
                    return false;
                }
                $Jobs = [];
                $Touched = false;
                foreach ($Config['sources'] as $Source) {
                    if (!$All && !$this->IsDue($Config, $Source)) {
                        continue;
                    }
                    $Job = $this->Job($Config, $Source, $Archive, $Touched);
                    if (count($Job['missing']) > 0) {
                        $Jobs[] = $Job;
                        continue;
                    }
                    $Error = $this->Finish($Config, $Job);
                    $Error === '' ? $Variables++ : $Errors[] = $Error;
                }
                if ($Touched) {
                    $this->WriteArchive($Archive);
                }
                return $Jobs;
            });
            if ($Jobs === null) {
                return $this->Result(self::ST_BUSY, $this->Translate('A translation is already running.'), $None);
            }
            if ($Jobs === false) {
                $Error = $this->Translate('The archive cannot be read.');
                $this->SetStatus(self::STATUS_ARCHIVE);
                $this->SetValue('LastError', $Error);
                return $this->Result(self::ST_ARCHIVE, $Error, $None);
            }

            // 2. Request the missing translations, each only once.
            $Items = [];
            foreach ($Jobs as $Job) {
                foreach ($Job['missing'] as $Code) {
                    $Items[$Job['key'] . ' ' . $Code] = ['text' => $Job['text'], 'target' => $Code, 'context' => $Job['context'], 'key' => $Job['key']];
                }
            }
            $Items = array_values($Items);
            $Answer = ['texts' => [], 'errors' => [], 'retry' => false, 'auth' => false, 'usage' => [0, 0]];
            if (count($Items) > 0) {
                if ($this->ReadAttributeBoolean('AuthFailed') && !$All) {
                    // Paused until the configuration is applied or a run by hand succeeds.
                    return $this->Result(self::ST_SERVICE, $this->GetValue('LastError'), ['Variables' => $Variables, 'Requested' => 0]);
                }
                $Answer = $this->Service($Config)->Translate($Items);
                foreach ($Answer['errors'] as $Message) {
                    $Errors[] = $this->Errors([$Message]);
                }
                $this->WriteAttributeBoolean('AuthFailed', $Answer['auth']);
                $this->SetStatus($Answer['auth'] ? self::STATUS_AUTH : IS_ACTIVE);
            }

            // 3. Archive and write the results.
            $Changed = false;
            if (count($Answer['texts']) > 0) {
                $Stored = $this->WithDataLock(function () use ($Config, $Jobs, $Items, $Answer, &$Errors, &$Variables, &$Changed): bool {
                    $New = [];
                    foreach ($Answer['texts'] as $Index => $Text) {
                        $New[$Items[$Index]['key']][$Items[$Index]['target']] = $Text;
                    }
                    $Archive = $this->ReadArchive();
                    $Stored = false;
                    if ($Archive !== null) {
                        foreach ($Jobs as $Job) {
                            if (isset($New[$Job['key']])) {
                                $this->Remember($Archive, $Job['key'], $Job['text'], $New[$Job['key']]);
                            }
                        }
                        $Stored = $this->WriteArchive($Archive);
                    }
                    foreach ($Jobs as $Job) {
                        if (!IPS_VariableExists($Job['source'])) {
                            continue;
                        }
                        // Changed again during the request: the next run takes care of the new text.
                        if (GetValue($Job['source']) !== $Job['text']) {
                            $Changed = true;
                            continue;
                        }
                        $Texts = $Job['texts'] + ($New[$Job['key']] ?? []);
                        if (count($Texts) === 0) {
                            continue;
                        }
                        $Job['texts'] = $Texts;
                        $Job['missing'] = array_values(array_diff($Job['missing'], array_keys($Texts)));
                        $Error = $this->Finish($Config, $Job);
                        $Error === '' ? $Variables++ : $Errors[] = $Error;
                    }
                    return $Stored;
                });
                if ($Stored === null) {
                    // Lock timeout: nothing was written, so the variables are still due.
                    $Changed = true;
                } elseif ($Stored === false) {
                    $Errors[] = $this->Translate('The archive cannot be written.');
                }
            }

            $Errors = array_values(array_unique($Errors));
            $Error = implode("\n", $Errors);
            $Requested = count($Answer['texts']);
            if ($Variables > 0) {
                $this->SetValue('LastRun', time());
            }
            $this->SetValue('LastError', $Error);
            if ($Requested > 0 || $Error !== '') {
                // Claude counts tokens (input, output), DeepL characters (input only).
                $Text = $Config['provider'] === 'deepl'
                    ? sprintf($this->Translate('%d translations requested, %d characters.'), $Requested, $Answer['usage'][0])
                    : sprintf($this->Translate('%d translations requested, %d input / %d output tokens.'), $Requested, $Answer['usage'][0], $Answer['usage'][1]);
                $this->LogMessage($Text . ($Error !== '' ? ' ' . $Error : ''), $Error !== '' ? KL_WARNING : KL_MESSAGE);
            }
            if ($Changed) {
                $this->Schedule();
            }
            if ($Answer['retry']) {
                $this->SetTimerInterval('Retry', self::RETRY_MINUTES * 60 * 1000);
            }
            $Status = $Error === '' ? self::ST_OK : ($Variables > 0 ? self::ST_PARTIAL : self::ST_SERVICE);
            return $this->Result($Status, $Error, ['Variables' => $Variables, 'Requested' => $Requested]);
        } finally {
            IPS_SemaphoreLeave($Lock);
        }
    }

    /**
     * What is to do for a source variable: texts (language => translation) known
     * so far and the languages still missing. An empty text needs no service.
     */
    private function Job(array $Config, int $Source, array &$Archive, bool &$Touched): array
    {
        $Text = (string)GetValue($Source);
        $Job = ['source' => $Source, 'text' => $Text, 'context' => '', 'key' => '', 'texts' => [], 'missing' => []];
        if (trim($Text) === '') {
            $Job['texts'] = array_fill_keys($Config['targets'], '');
            return $Job;
        }
        $Job['context'] = trim((string)IPS_GetObject($Source)['ObjectInfo']);
        $Job['key'] = $this->Key($Config, $Text, $Job['context']);
        $Known = $Archive[$Job['key']]['t'] ?? [];
        foreach ($Config['targets'] as $Code) {
            if (isset($Known[$Code])) {
                $Job['texts'][$Code] = $Known[$Code];
            } else {
                $Job['missing'][] = $Code;
            }
        }
        // The day of the last use is enough to tell old texts from current ones and saves write accesses.
        if (count($Known) > 0 && $Archive[$Job['key']]['u'] !== date('Y-m-d')) {
            $this->Remember($Archive, $Job['key'], $Text, []);
            $Touched = true;
        }
        return $Job;
    }

    private function Fingerprint(array $Config, string $Text): string
    {
        return hash('sha256', implode("\0", [$Config['source'], implode(',', $Config['targets']), $Config['separate'] ? '1' : '0', $Text]));
    }

    private function IsDue(array $Config, int $Source): bool
    {
        if (($this->ReadMap('Done')[$Source] ?? '') !== $this->Fingerprint($Config, (string)GetValue($Source))) {
            return true;
        }
        foreach ($this->TargetIdents($Config) as $Ident) {
            if (@IPS_GetObjectIDByIdent($Ident, $Source) === false) {
                return true;
            }
        }
        return false;
    }

    /** Writes the known translations; the source counts as done when no language is missing. Result: error. */
    private function Finish(array $Config, array $Job): string
    {
        $Error = $this->WriteTargets($Config, $Job['source'], $Job['texts']);
        if ($Error === '' && count($Job['missing']) === 0) {
            $Done = $this->ReadMap('Done');
            $Done[$Job['source']] = $this->Fingerprint($Config, $Job['text']);
            $this->WriteAttributeString('Done', (string)json_encode((object)$Done));
        }
        return $Error;
    }

    // ---------------------------------------------------------------------
    // Translation variables
    // ---------------------------------------------------------------------

    /** Idents of the translation variables: language code => ident, or only the JSON variable. */
    private function TargetIdents(array $Config): array
    {
        if (!$Config['separate']) {
            return ['' => self::JSON_IDENT];
        }
        $Idents = [];
        foreach ($Config['targets'] as $Code) {
            $Idents[$Code] = self::Ident($Code);
        }
        return $Idents;
    }

    /** Idents may only contain letters, digits and underscores: pt-BR becomes pt_BR. */
    private static function Ident(string $Code): string
    {
        return str_replace('-', '_', $Code);
    }

    private function WriteTargets(array $Config, int $Source, array $Texts): string
    {
        if (!$Config['separate']) {
            $ID = $this->TargetVariable($Source, self::JSON_IDENT, $this->Translate('Translations'), 1);
            if ($ID === 0) {
                return sprintf($this->Translate('The translation variable below %d cannot be created.'), $Source);
            }
            // Languages without a new translation keep the old one.
            $Old = json_decode((string)GetValue($ID), true);
            $Old = is_array($Old) ? $Old : [];
            $Json = [];
            foreach ($Config['targets'] as $Code) {
                if (isset($Texts[$Code]) || isset($Old[$Code])) {
                    $Json[$Code] = $Texts[$Code] ?? $Old[$Code];
                }
            }
            $this->WriteText($ID, (string)json_encode((object)$Json, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE));
            return '';
        }
        $Position = 0;
        foreach ($Config['targets'] as $Code) {
            $Position++;
            if (!isset($Texts[$Code])) {
                continue;
            }
            $ID = $this->TargetVariable($Source, self::Ident($Code), $Config['languages'][$Code]['name'], $Position);
            if ($ID === 0) {
                return sprintf($this->Translate('The translation variable below %d cannot be created.'), $Source);
            }
            $this->WriteText($ID, $Texts[$Code]);
        }
        return '';
    }

    private function WriteText(int $ID, string $Text): void
    {
        if (GetValue($ID) !== $Text) {
            SetValue($ID, $Text);
        }
    }

    /** ID of the translation variable, created if necessary; 0 if that is not possible. */
    private function TargetVariable(int $Source, string $Ident, string $Name, int $Position): int
    {
        $ID = @IPS_GetObjectIDByIdent($Ident, $Source);
        if ($ID !== false) {
            return IPS_VariableExists($ID) && IPS_GetVariable($ID)['VariableType'] === VARIABLETYPE_STRING ? $ID : 0;
        }
        $ID = IPS_CreateVariable(VARIABLETYPE_STRING);
        if (!IPS_SetParent($ID, $Source) || !IPS_SetIdent($ID, $Ident)) {
            IPS_DeleteVariable($ID);
            return 0;
        }
        IPS_SetName($ID, $Name);
        IPS_SetPosition($ID, $Position);
        $this->WriteAttributeString('Created', (string)json_encode([...array_values($this->ReadMap('Created')), $ID]));
        return $ID;
    }

    // ---------------------------------------------------------------------
    // Archive: {key: {s: source text, u: day of last use, t: {language: translation}}}, oldest use first
    // ---------------------------------------------------------------------

    /** The same text with another context may need another translation. */
    private function Key(array $Config, string $Text, string $Context): string
    {
        return hash('sha256', implode("\0", [$Config['source'], $Context, $Text]));
    }

    private function Remember(array &$Archive, string $Key, string $Text, array $Translations): void
    {
        $Entry = ['s' => $Text, 'u' => date('Y-m-d'), 't' => $Translations + ($Archive[$Key]['t'] ?? [])];
        unset($Archive[$Key]);
        $Archive[$Key] = $Entry;
    }

    private function ArchiveID(): int
    {
        $ID = @IPS_GetObjectIDByIdent(self::ARCHIVE_IDENT, $this->InstanceID);
        return $ID !== false && IPS_MediaExists($ID) ? $ID : 0;
    }

    /** Creates the media object if it does not exist. Result: ID or 0. */
    private function CreateArchive(): int
    {
        $ID = $this->ArchiveID();
        if ($ID > 0) {
            return $ID;
        }
        $ID = IPS_CreateMedia(self::MEDIATYPE_DOCUMENT);
        IPS_SetParent($ID, $this->InstanceID);
        IPS_SetIdent($ID, self::ARCHIVE_IDENT);
        IPS_SetName($ID, $this->Translate('Translation archive'));
        IPS_SetHidden($ID, true);
        IPS_SetMediaCached($ID, false);
        // The object ID makes the file name unique, also for copied instances.
        $File = IPS_GetKernelDir() . 'media' . DIRECTORY_SEPARATOR . 'TextTranslator_' . $ID . '.json';
        if (!IPS_SetMediaFile($ID, $File, false) || !IPS_SetMediaContent($ID, base64_encode($this->EncodeArchive([])))) {
            IPS_DeleteMedia($ID, true);
            return 0;
        }
        return $ID;
    }

    /**
     * null = unreadable. That is never treated as empty: the next write would
     * destroy translations that were paid for. ClearArchive() starts over.
     */
    private function ReadArchive(): ?array
    {
        $ID = $this->CreateArchive();
        if ($ID === 0) {
            return null;
        }
        $Raw = base64_decode((string)@IPS_GetMediaContent($ID), true);
        $Data = is_string($Raw) ? json_decode($Raw, true) : null;
        return is_array($Data) && ($Data['version'] ?? 0) === self::ARCHIVE_VERSION && is_array($Data['texts'] ?? null) ? $Data['texts'] : null;
    }

    /** Writes the archive; the texts not used for the longest time are dropped beyond the limits. */
    private function WriteArchive(array $Archive): bool
    {
        $ID = $this->CreateArchive();
        if ($ID === 0) {
            return false;
        }
        $Limit = max(1, $this->ReadPropertyInteger('ArchiveLimit'));
        if (count($Archive) > $Limit) {
            $Archive = array_slice($Archive, -$Limit, null, true);
        }
        $Json = $this->EncodeArchive($Archive);
        while (strlen($Json) > self::ARCHIVE_BYTES && count($Archive) > 1) {
            $Archive = array_slice($Archive, (int)ceil(count($Archive) / 10), null, true);
            $Json = $this->EncodeArchive($Archive);
        }
        return IPS_SetMediaContent($ID, base64_encode($Json));
    }

    private function EncodeArchive(array $Archive): string
    {
        return (string)json_encode(
            ['version' => self::ARCHIVE_VERSION, 'texts' => (object)$Archive],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_INVALID_UTF8_SUBSTITUTE
        );
    }

    // ---------------------------------------------------------------------
    // Configuration and helpers
    // ---------------------------------------------------------------------

    /**
     * Validates the configuration. Result: [config or null, status, message].
     * A valid configuration may come with a warning about single variables.
     */
    private function LoadConfig(bool $NeedVariables = true): array
    {
        $Languages = $this->Languages();
        foreach (array_keys($Languages) as $Code) {
            if (!preg_match('/^[A-Za-z]{2,3}(-[A-Za-z0-9]{2,8})*$/', (string)$Code)) {
                return [null, self::STATUS_LANGUAGES, sprintf($this->Translate('Invalid language code "%s".'), $Code)];
            }
        }
        if (count($Languages) !== count($this->ReadList('Languages'))
            || count(array_unique(array_map('strtolower', array_keys($Languages)))) !== count($Languages)) {
            return [null, self::STATUS_LANGUAGES, $this->Translate('A language occurs more than once.')];
        }
        $Source = $this->ReadPropertyString('SourceLanguage');
        if (count($Languages) < 2 || !isset($Languages[$Source])) {
            return [null, self::STATUS_LANGUAGES, $this->Translate('At least two languages are needed, one of them the source language.')];
        }
        $Config = [
            'provider' => $this->Provider(), 'languages' => $Languages, 'source' => $Source, 'sources' => [],
            'targets' => array_values(array_diff(array_keys($Languages), [$Source])),
            'separate' => $this->ReadPropertyBoolean('SeparateVariables')
        ];

        $Warnings = [];
        $IDs = array_values(array_unique(array_map(static fn(array $Row): int => (int)($Row['VariableID'] ?? 0), $this->ReadList('Variables'))));
        $Created = $this->ReadMap('Created');
        foreach ($IDs as $ID) {
            if (!IPS_VariableExists($ID) || IPS_GetVariable($ID)['VariableType'] !== VARIABLETYPE_STRING) {
                $Warnings[] = sprintf($this->Translate('Variable %d does not exist or is not a string variable.'), $ID);
            } elseif (in_array($ID, $Created, true)) {
                // Would translate its own output again and again.
                $Warnings[] = sprintf($this->Translate('Variable %d is a translation itself and is ignored.'), $ID);
            } else {
                $Config['sources'][] = $ID;
            }
        }
        if ($NeedVariables && count($Config['sources']) === 0) {
            $Warnings[] = $this->Translate('Please select at least one string variable.');
            return [null, self::STATUS_VARIABLES, implode(' ', $Warnings)];
        }
        if ($this->ServiceKey() === '') {
            return [null, self::STATUS_NO_KEY, $this->Translate('No API key entered.')];
        }
        return [$Config, IS_ACTIVE, implode(' ', $Warnings)];
    }

    /** Languages by code: name for Claude, code for DeepL. */
    private function Languages(): array
    {
        $Languages = [];
        foreach ($this->ReadList('Languages') as $Language) {
            $Code = trim((string)($Language['Code'] ?? ''));
            $Name = trim((string)($Language['Name'] ?? ''));
            $DeepL = strtoupper(trim((string)($Language['DeepL'] ?? '')));
            $Languages[$Code] = ['name' => $Name !== '' ? $Name : $Code, 'deepl' => $DeepL !== '' ? $DeepL : strtoupper($Code)];
        }
        return $Languages;
    }

    private function Provider(): string
    {
        return $this->ReadPropertyString('Provider') === 'deepl' ? 'deepl' : 'claude';
    }

    private function ServiceKey(): string
    {
        return trim($this->ReadPropertyString($this->Provider() === 'deepl' ? 'DeepLKey' : 'ClaudeKey'));
    }

    private function Service(array $Config): TranslationService
    {
        $Model = $this->ReadPropertyString('Model');
        return $this->CreateService([
            'provider' => $this->Provider(),
            'key' => $this->ServiceKey(),
            'model' => in_array($Model, TranslationService::MODELS, true) ? $Model : TranslationService::MODELS[0],
            'instructions' => $this->ReadPropertyString('Instructions'),
            'formality' => $this->ReadPropertyString('Formality'),
            'source' => $Config['source'] ?? '',
            'languages' => $Config['languages'] ?? []
        ]);
    }

    /** Replaced in the tests. */
    protected function CreateService(array $Settings): TranslationService
    {
        return new TranslationService($Settings);
    }

    /** Texts of the errors reported by the service as [format, arguments…]. */
    private function Errors(array $Errors): string
    {
        return implode("\n", array_unique(array_map(
            fn(array $Error): string => trim(vsprintf($this->Translate($Error[0]), array_slice($Error, 1))),
            $Errors
        )));
    }

    /** Runs $Action while holding the lock on archive and attributes. null = lock timeout. */
    private function WithDataLock(callable $Action): mixed
    {
        $Lock = 'TEXTR_Data_' . $this->InstanceID;
        if (!IPS_SemaphoreEnter($Lock, self::LOCK_TIMEOUT)) {
            $this->SendDebug('Lock', 'Timeout', 0);
            return null;
        }
        try {
            return $Action();
        } finally {
            IPS_SemaphoreLeave($Lock);
        }
    }

    private function ReadMap(string $Attribute): array
    {
        $Data = json_decode($this->ReadAttributeString($Attribute), true);
        return is_array($Data) ? $Data : [];
    }

    private function ReadList(string $Property): array
    {
        $List = json_decode($this->ReadPropertyString($Property), true);
        return is_array($List) ? array_values(array_filter($List, 'is_array')) : [];
    }

    /** Result array of the script functions. */
    private function Result(int $Status, string $Message = '', array $Extra = []): array
    {
        return ['Status' => $Status, 'Message' => $Message] + $Extra;
    }
}
