<?php
// Standalone behavioural tests with a simulated Symcon kernel and simulated services.
declare(strict_types=1);
error_reporting(E_ALL);
set_error_handler(static function (int $no, string $text, string $file, int $line): bool {
    if (!(error_reporting() & $no)) { return false; }
    throw new ErrorException($text, 0, $no, $file, $line);
});

const VM_UPDATE = 10603; const IPS_KERNELSTARTED = 10001; const KR_READY = 10103; const IS_ACTIVE = 102;
const KL_WARNING = 10206; const KL_MESSAGE = 10201; const VARIABLETYPE_STRING = 3;

$O = []; $media = []; $locks = []; $runlevel = KR_READY; $links = []; $failParent = false; $nextID = 10000; $lockOrder = [];
function obj(string $type, int $parent = 0, string $ident = '', mixed $value = '', int $vt = 3): int {
    global $O, $nextID; $id = ++$nextID;
    $O[$id] = ['type' => $type, 'ParentID' => $parent, 'ObjectIdent' => $ident, 'ObjectInfo' => '', 'name' => '', 'value' => $value, 'vt' => $vt];
    return $id;
}
function IPS_GetKernelRunlevel(): int { return $GLOBALS['runlevel']; }
function IPS_GetKernelDir(): string { return '/kernel/'; }
function IPS_VariableExists(int $id): bool { return ($GLOBALS['O'][$id]['type'] ?? '') === 'var'; }
function IPS_MediaExists(int $id): bool { return ($GLOBALS['O'][$id]['type'] ?? '') === 'media'; }
function IPS_GetVariable(int $id): array { return ['VariableType' => $GLOBALS['O'][$id]['vt']]; }
function IPS_GetObject(int $id): array {
    $children = array_filter($GLOBALS['O'], static fn($o) => $o['ParentID'] === $id);
    return $GLOBALS['O'][$id] + ['HasChildren' => count($children) > 0];
}
function IPS_GetObjectIDByIdent(string $ident, int $parent): int|false {
    foreach ($GLOBALS['O'] as $id => $o) { if ($o['ParentID'] === $parent && $o['ObjectIdent'] === $ident) { return $id; } }
    trigger_error('ident not found', E_USER_WARNING); return false;
}
function IPS_CreateVariable(int $type): int { return obj('var', 0, '', '', $type); }
function IPS_DeleteVariable(int $id): bool { unset($GLOBALS['O'][$id]); return true; }
function IPS_SetParent(int $id, int $p): bool { if ($GLOBALS['failParent']) { return false; } $GLOBALS['O'][$id]['ParentID'] = $p; return true; }
function IPS_SetIdent(int $id, string $i): bool {
    if (!preg_match('/^[A-Za-z0-9_]+$/', $i)) { trigger_error('invalid ident', E_USER_WARNING); return false; }
    $GLOBALS['O'][$id]['ObjectIdent'] = $i; return true;
}
function IPS_SetName(int $id, string $n): bool { $GLOBALS['O'][$id]['name'] = $n; return true; }
function IPS_SetPosition(int $id, int $n): bool { return true; }
function IPS_SetHidden(int $id, bool $h): bool { return true; }
function IPS_GetLinkList(): array { return array_keys($GLOBALS['links']); }
function IPS_GetLink(int $id): array { return ['TargetID' => $GLOBALS['links'][$id]]; }
function IPS_GetEventList(): array { return []; }
function IPS_CreateMedia(int $t): int { return obj('media'); }
function IPS_DeleteMedia(int $id, bool $f): bool { unset($GLOBALS['O'][$id], $GLOBALS['media'][$id]); return true; }
function IPS_SetMediaCached(int $id, bool $c): bool { return true; }
function IPS_SetMediaFile(int $id, string $f, bool $e): bool { return true; }
$mediaWrites = 0;
function IPS_SetMediaContent(int $id, string $c): bool { $GLOBALS['mediaWrites']++; $GLOBALS['media'][$id] = $c; return true; }
function IPS_GetMediaContent(int $id): string { return $GLOBALS['media'][$id] ?? ''; }
function GetValue(int $id): mixed { return $GLOBALS['O'][$id]['value']; }
function SetValue(int $id, mixed $v): bool {
    $old = $GLOBALS['O'][$id]['value']; $GLOBALS['O'][$id]['value'] = $v;
    foreach ($GLOBALS['modules'] as $m) { if (in_array(VM_UPDATE, $m->messages[$id] ?? [], true)) { $m->MessageSink(0, $id, VM_UPDATE, [$v, $v !== $old, $old]); } }
    return true;
}
function IPS_SemaphoreEnter(string $n, int $t): bool { if (isset($GLOBALS['locks'][$n])) { return false; } return $GLOBALS['locks'][$n] = true; }
function IPS_SemaphoreLeave(string $n): void { unset($GLOBALS['locks'][$n]); }

class IPSModuleStrict {
    public array $properties = [], $attributes = [], $messages = [], $references = [], $timers = [], $values = [], $log = [], $untranslated = [];
    public int $status = 0; private ?array $de = null;
    public function __construct(public int $InstanceID) {}
    public function Create(): void {} public function ApplyChanges(): void {}
    protected function RegisterPropertyString(string $n, string $v): void { $this->properties[$n] = $v; }
    protected function RegisterPropertyInteger(string $n, int $v): void { $this->properties[$n] = $v; }
    protected function RegisterPropertyBoolean(string $n, bool $v): void { $this->properties[$n] = $v; }
    protected function RegisterAttributeString(string $n, string $v): void { $this->attributes[$n] = $v; }
    protected function RegisterAttributeBoolean(string $n, bool $v): void { $this->attributes[$n] = $v; }
    protected function RegisterVariableString(string $n, string $c, string $p, int $o): void { $this->values[$n] = ''; }
    protected function RegisterVariableInteger(string $n, string $c, string $p, int $o): void { $this->values[$n] = 0; }
    protected function RegisterTimer(string $n, int $i, string $s): void { $this->timers[$n] = $i; }
    protected function SetTimerInterval(string $n, int $i): void { $this->timers[$n] = $i; }
    protected function ReadPropertyString(string $n): string { return $this->properties[$n]; }
    protected function ReadPropertyInteger(string $n): int { return $this->properties[$n]; }
    protected function ReadPropertyBoolean(string $n): bool { return $this->properties[$n]; }
    protected function ReadAttributeString(string $n): string { return $this->attributes[$n]; }
    protected function ReadAttributeBoolean(string $n): bool { return $this->attributes[$n]; }
    protected function WriteAttributeString(string $n, string $v): void { $this->attributes[$n] = $v; }
    protected function WriteAttributeBoolean(string $n, bool $v): void { $this->attributes[$n] = $v; }
    protected function RegisterMessage(int $s, int $m): void { $this->messages[$s] = array_unique([...($this->messages[$s] ?? []), $m]); }
    protected function UnregisterMessage(int $s, int $m): void { unset($this->messages[$s]); }
    protected function GetMessageList(): array { return $this->messages; }
    protected function RegisterReference(int $i): void { $this->references[$i] = $i; }
    protected function UnregisterReference(int $i): void { unset($this->references[$i]); }
    protected function GetReferenceList(): array { return array_values($this->references); }
    protected function SetStatus(int $s): void { $this->status = $s; }
    protected function GetStatus(): int { return $this->status; }
    protected function SetValue(string $n, mixed $v): void { $this->values[$n] = $v; }
    protected function GetValue(string $n): mixed { return $this->values[$n]; }
    public array $fields = [];
    protected function UpdateFormField(string $f, string $p, mixed $v): void { $this->fields[$f][$p] = $v; }
    protected function SendDebug(string $a, string $b, int $c): void {}
    protected function LogMessage(string $m, int $t): void { $this->log[] = $m; }
    protected function Translate(string $t): string {
        $this->de ??= json_decode(file_get_contents(__DIR__ . '/../TextTranslator/locale.json'), true)['translations']['de'];
        if (!isset($this->de[$t])) { $this->untranslated[] = $t; }
        return $t;
    }
}
require __DIR__ . '/../TextTranslator/module.php';
use Cassanis\TextTranslator\TextPattern;
use Cassanis\TextTranslator\TranslationService;

$modules = []; $calls = []; $handler = null; $checks = 0; $failed = 0;
class TestModule extends TextTranslator {
    protected function CreateService(array $Settings): TranslationService {
        return new TranslationService($Settings, static function (string $method, string $url, ?array $body, array $headers): array {
            check(!array_filter(array_keys($GLOBALS['locks']), static fn($l) => str_starts_with($l, 'TEXTR_Data')), 'no data lock during a request');
            $GLOBALS['calls'][] = compact('method', 'url', 'body', 'headers');
            return ($GLOBALS['handler'])($url, $body);
        });
    }
}
function check(bool $ok, string $name): void {
    $GLOBALS['checks']++; if (!$ok) { $GLOBALS['failed']++; echo "FAILED: $name (line " . debug_backtrace()[0]['line'] . ")\n"; }
}
function same(mixed $want, mixed $have, string $name): void {
    $GLOBALS['checks']++;
    if ($want !== $have) { $GLOBALS['failed']++; echo "FAILED: $name (line " . debug_backtrace()[0]['line'] . ")\n  want " . json_encode($want) . "\n  have " . json_encode($have) . "\n"; }
}
/** Simulated services: "Hallo" becomes "[French] Hallo" or "[FR] Hallo". */
function service(string $url, ?array $body): array {
    if (str_contains($url, 'deepl')) {
        return ['code' => 200, 'error' => '', 'json' => ['translations' => array_map(static fn($t) => ['text' => "[{$body['target_lang']}] $t"], $body['text'])]];
    }
    $out = [];
    foreach (claudeInput($body) as $t) { foreach ($t['translations'] as $x) { $out[] = ['id' => $x['id'], 'text' => "[{$x['language']}] {$t['text']}"]; } }
    return claude(json_encode(['translations' => $out]));
}
function claudeInput(array $body): array { $c = $body['messages'][0]['content']; return json_decode(substr($c, strpos($c, '{')), true)['texts']; }
function claude(string $text, string $stop = 'end_turn'): array {
    return ['code' => 200, 'error' => '', 'json' => ['stop_reason' => $stop, 'usage' => ['input_tokens' => 10, 'output_tokens' => 5], 'content' => [['type' => 'thinking', 'thinking' => ''], ['type' => 'text', 'text' => $text]]]];
}
function fail(int $code): callable { return static fn() => ['code' => $code, 'json' => ['error' => ['message' => 'detail 100%']], 'error' => 'timeout']; }
function setup(array $texts, array $props = []): array {
    global $O, $media, $locks, $modules, $calls, $handler, $links, $failParent, $runlevel;
    $O = $media = $locks = $modules = $calls = $links = []; $failParent = false; $runlevel = KR_READY; $handler = 'service';
    $m = new TestModule(obj('instance')); $modules[] = $m; $m->Create();
    $ids = array_map(static fn($t) => obj('var', 0, '', $t), $texts);
    $m->properties = array_merge($m->properties, ['ClaudeKey' => 'k', 'DeepLKey' => 'd:fx', 'Variables' => json_encode(array_map(static fn($i) => ['VariableID' => $i], $ids))], $props);
    $m->ApplyChanges();
    return [$m, ...$ids];
}
function run(TestModule $m): void { if ($m->timers['Run'] > 0 || $m->timers['Retry'] > 0) { $m->RequestAction('Run', ''); } }
function child(int $id, string $ident): mixed { $c = @IPS_GetObjectIDByIdent($ident, $id); return $c === false ? null : GetValue($c); }
function archive(TestModule $m): array { return json_decode(base64_decode($GLOBALS['media'][IPS_GetObjectIDByIdent('Archive', $m->InstanceID)]), true)['texts']; }

// --- Basic flow, one variable per language
[$m, $a] = setup(['Hallo']);
same(IS_ACTIVE, $m->status, 'active'); same(1000, $m->timers['Run'], 'scheduled');
run($m);
same('[French] Hallo', child($a, 'fr'), 'French'); same('[English] Hallo', child($a, 'en'), 'English'); same(null, child($a, 'de'), 'no source language');
same(1, count($calls), 'one request for both languages'); same(1, count(claudeInput($calls[0]['body'])), 'text sent only once');
check(in_array('anthropic-beta: server-side-fallback-2026-07-01', $calls[0]['headers'], true) && $calls[0]['body']['fallbacks'] === 'default', 'fallback enabled');
check($m->values['LastRun'] > 0 && $m->values['LastError'] === '', 'status variables');
SetValue($a, 'Welt'); same('[French] Hallo', child($a, 'fr'), 'old translation stays'); run($m); same('[French] Welt', child($a, 'fr'), 'updated');
SetValue($a, 'Hallo'); same('[French] Hallo', child($a, 'fr'), 'archive hit written at once'); same(0, $m->timers['Run'], 'no run needed'); same(2, count($calls), 'no request');
SetValue($a, '  '); same('', child($a, 'fr'), 'empty text empties the translation'); same(2, count($calls), 'no request for empty text');
SetValue($a, '  '); same(0, $m->timers['Run'], 'same value again is ignored');
SetValue($a, 'Schnell 1'); SetValue($a, 'Schnell 2'); run($m); same(3, count($calls), 'quick changes are merged'); same('[English] Schnell 2', child($a, 'en'), 'last text wins');

// --- Restart: nothing to do; changes during the downtime are caught up; hand edits survive
SetValue(IPS_GetObjectIDByIdent('fr', $a), 'von Hand'); $n = count($calls);
$m->ApplyChanges(); run($m); same($n, count($calls), 'no request after restart'); same('von Hand', child($a, 'fr'), 'hand edit survives a restart');
$O[$a]['value'] = 'Offline'; $m->ApplyChanges(); run($m); same('[French] Offline', child($a, 'fr'), 'caught up');
$runlevel = 0; $m->timers['Run'] = 0; $m->ApplyChanges(); same(0, $m->timers['Run'], 'waits for the kernel');
$runlevel = KR_READY; $m->MessageSink(0, 0, IPS_KERNELSTARTED, []); same(1000, $m->timers['Run'], 'starts with the kernel');
IPS_DeleteVariable(IPS_GetObjectIDByIdent('fr', $a)); run($m); same('[French] Offline', child($a, 'fr'), 'deleted translation is restored');

// --- Context
[$m, $a, $b] = setup(['Bank', 'Bank']); $O[$a]['ObjectInfo'] = 'Möbel im Garten'; run($m);
$in = claudeInput($calls[0]['body']); same(2, count($in), 'one entry per context'); same('Möbel im Garten', $in[0]['context'], 'context sent'); check(!isset($in[1]['context']), 'no empty context');
same(2, count(archive($m)), 'archive separates contexts');
$O[$a]['ObjectInfo'] = 'Geldinstitut'; $m->ApplyChanges(); run($m); same(1, count($calls), 'changed info alone does not translate');
same(0, $m->TranslateAll()['Status'], 'translate now'); same(2, count($calls), 'new context is used by "Translate now"');
[$m, $a, $b] = setup(['Gleich', 'Gleich']); run($m); same(2, count(claudeInput($calls[0]['body'])[0]['translations']), 'same text requested once'); same('[French] Gleich', child($b, 'fr'), 'both written');

// --- JSON mode, languages with variant
$langs = json_encode([['Code' => 'de', 'Name' => 'German', 'DeepL' => ''], ['Code' => 'pt-BR', 'Name' => 'Portuguese (Brazil)', 'DeepL' => ''], ['Code' => 'fr', 'Name' => 'French', 'DeepL' => '']]);
[$m, $a] = setup(["Größe\n\"x\""], ['SeparateVariables' => false, 'LineByLine' => false, 'Languages' => $langs]); run($m);
same(['pt-BR' => "[Portuguese (Brazil)] Größe\n\"x\"", 'fr' => "[French] Größe\n\"x\""], json_decode(child($a, 'translated'), true), 'JSON'); check(str_contains(child($a, 'translated'), 'Größe'), 'readable JSON');
$m->properties['SeparateVariables'] = true; $m->ApplyChanges(); run($m); same("[Portuguese (Brazil)] Größe\n\"x\"", child($a, 'pt_BR'), 'ident with underscore'); same(1, count($calls), 'mode change uses the archive');
check(child($a, 'translated') !== null, 'old variable is not deleted automatically');
$links[1] = IPS_GetObjectIDByIdent('translated', $a); same([0, 1], [$m->CleanUp()['Deleted'], $m->CleanUp()['Kept']], 'linked variable is kept');
$links = []; same(1, $m->CleanUp()['Deleted'], 'cleaned up'); same(null, child($a, 'translated'), 'JSON variable gone'); check(child($a, 'fr') !== null, 'current ones stay');
$foreign = obj('var', $a, 'xy', 'fremd'); same(0, $m->CleanUp()['Deleted'], 'foreign variables are never deleted'); check(IPS_VariableExists($foreign), 'foreign variable exists');

// --- DeepL
[$m, $a, $b] = setup(['Eins', 'Zwei'], ['Provider' => 'deepl', 'Formality' => 'prefer_more']); $O[$b]['ObjectInfo'] = 'Zahl'; run($m);
same(4, count($calls), 'one request per language and context'); same('https://api-free.deepl.com/v2/translate', $calls[0]['url'], 'free host');
same(['Eins'], $calls[0]['body']['text'], 'text'); same('DE', $calls[0]['body']['source_lang'], 'source'); same('prefer_more', $calls[0]['body']['formality'], 'formality');
same('[EN-GB] Zwei', child($b, 'en'), 'English variant'); check(count(array_filter($calls, static fn($c) => ($c['body']['context'] ?? '') === 'Zahl')) === 2, 'context sent');
$handler = static fn($url, $body) => $body['target_lang'] === 'FR' ? ['code' => 456, 'json' => null, 'error' => ''] : service($url, $body);
SetValue($a, 'Drei'); run($m); same('[EN-GB] Drei', child($a, 'en'), 'successful language is written'); same('[FR] Eins', child($a, 'fr'), 'failed language keeps the old text');
check(str_contains($m->values['LastError'], 'quota'), 'quota error'); same(0, $m->timers['Retry'], 'no retry for used up quota');
$handler = 'service'; $n = count($calls); $m->ApplyChanges(); run($m); same($n + 1, count($calls), 'only the missing language'); same('[FR] Drei', child($a, 'fr'), 'completed');

// --- Errors of the service
[$m, $a] = setup(['Hallo']); $handler = fail(529); run($m); same(900000, $m->timers['Retry'], 'retry'); same('Error 529 of the translation service: detail 100%', $m->values['LastError'], 'error text');
same(null, child($a, 'fr'), 'nothing written'); $handler = 'service'; run($m); same('[French] Hallo', child($a, 'fr'), 'retry succeeds'); same('', $m->values['LastError'], 'error cleared');
[$m, $a] = setup(['Hallo']); $handler = fail(0); run($m); check($m->timers['Retry'] > 0, 'retry without connection');
[$m, $a] = setup(['Hallo']); $handler = fail(401); run($m); same(204, $m->status, 'key rejected'); same(0, $m->timers['Retry'], 'no retry');
SetValue($a, 'Neu'); run($m); same(1, count($calls), 'paused after a rejected key'); $handler = 'service'; same(0, $m->TranslateAll()['Status'], 'by hand'); same(IS_ACTIVE, $m->status, 'active again');
[$m, $a] = setup(['Hallo']); $handler = static fn() => claude('', 'refusal'); run($m); check(str_contains($m->values['LastError'], 'declined'), 'refusal');
[$m, $a] = setup(['Hallo']); $k = 0; $handler = static function ($u, $b) use (&$k) { return $k++ === 0 ? claude('{"tr', 'schema_enforcement_failed') : service($u, $b); }; run($m); same('[French] Hallo', child($a, 'fr'), 'schema failure is repeated once');
[$m, $a] = setup(['Hallo']); $handler = static fn() => claude('{"tr', 'schema_enforcement_failed'); run($m); same(2, count($calls), 'only once');
[$m, $a, $b] = setup(['Eins', 'Zwei']); $k = 0; $handler = static function ($u, $b) use (&$k) { return $k++ === 0 ? claude('{"tr', 'max_tokens') : service($u, $b); }; run($m); same(['[French] Eins', '[English] Zwei'], [child($a, 'fr'), child($b, 'en')], 'cut off answer is split');
[$m, $a] = setup(['Hallo']); $handler = static fn() => claude('{"translations":[{"id":0,"text":"Bonjour"},{"id":99,"text":"x"}]}'); run($m); same('Bonjour', child($a, 'fr'), 'partial answer'); same(null, child($a, 'en'), 'missing one stays open'); check($m->values['LastError'] !== '', 'reported');

// --- Change during the request
[$m, $a] = setup(['Alt']); $handler = static function ($u, $b) use ($a) { $GLOBALS['handler'] = 'service'; $r = service($u, $b); SetValue($a, 'Neu'); return $r; }; run($m);
same(null, child($a, 'fr'), 'outdated translation is not written'); same(1000, $m->timers['Run'], 'new run'); same(1, count(archive($m)), 'but archived'); run($m); same('[French] Neu', child($a, 'fr'), 'new text');
[$m, $a] = setup(['Alt']); $locks['TEXTR_Run_' . $m->InstanceID] = true; run($m); same(1000, $m->timers['Run'], 'busy: scheduled again');
[$m, $a] = setup(['Alt']); $locks['TEXTR_Data_' . $m->InstanceID] = true; run($m); same([IS_ACTIVE, 1000], [$m->status, $m->timers['Run']], 'data lock timeout is no archive error');

// --- Archive
[$m, $a] = setup(['T0'], ['ArchiveLimit' => 3]); run($m); foreach (range(1, 4) as $i) { SetValue($a, "T$i"); run($m); }
same(['T2', 'T3', 'T4'], array_column(archive($m), 's'), 'limit drops the oldest'); same(3, $m->GetArchiveInfo()['Texts'], 'info');
$id = IPS_GetObjectIDByIdent('Archive', $m->InstanceID); $data = json_decode(base64_decode($media[$id]), true); foreach ($data['texts'] as &$t) { $t['u'] = '2020-01-01'; } unset($t); $media[$id] = base64_encode(json_encode($data));
SetValue($a, 'T2'); same(['T3', 'T4', 'T2'], array_column(archive($m), 's'), 'a used text moves to the end'); $w = $mediaWrites; SetValue($a, 'T4'); SetValue($a, 'T2'); same($w + 1, $mediaWrites, 'last use is stored once a day');
$media[$id] = base64_encode('{"kaputt'); $n = count($calls); SetValue($a, 'T9'); run($m); same(205, $m->status, 'damaged archive'); same(base64_encode('{"kaputt'), $media[$id], 'is not overwritten'); same($n, count($calls), 'no request');
same(0, $m->ClearArchive()['Status'], 'clear'); same(IS_ACTIVE, $m->status, 'active again'); run($m); same('[French] T9', child($a, 'fr'), 'continues');
IPS_DeleteMedia($id, true); SetValue($a, 'T10'); run($m); same('[French] T10', child($a, 'fr'), 'deleted archive is created again');
[$m, $a] = setup([''], ['ArchiveLimit' => 20000]); foreach (range(1, 5) as $i) { SetValue($a, $i . str_repeat('ä', 200000)); run($m); }
check($m->GetArchiveInfo()['Bytes'] <= 4000000 && $m->GetArchiveInfo()['Texts'] >= 1, 'size limit');

// --- Configuration
[$m] = setup([]); same(IS_ACTIVE, $m->status, 'empty list is valid'); run($m); same([0, 0], [count($calls), $m->TranslateAll()['Status']], 'nothing to do'); check(!str_contains($m->GetConfigurationForm(), '⚠') && $m->values['LastError'] === '', 'no warning');
same('[French] Tag', $m->TranslateText('Tag', 'fr', '')['Text'], 'script function without variables'); $m->TranslateText('Tag', 'fr', ''); same([1, 1], [count($calls), count(archive($m))], 'uses the archive');
[$m] = setup([], ['Variables' => '[{"VariableID":77}]']); same(201, $m->status, 'only invalid variables'); same('[French] Tag', $m->TranslateText('Tag', 'fr', '')['Text'], 'script function still works');
[$m, $a] = setup(['x']); run($m); $m->properties['Variables'] = '[]'; $m->ApplyChanges(); same([IS_ACTIVE, []], [$m->status, array_filter(array_keys($m->messages))], 'last variable removed'); same(2, $m->CleanUp()['Deleted'], 'its translations can be cleaned up');
[$m] = setup(['x'], ['ClaudeKey' => '']); same(203, $m->status, 'no key');
foreach (['[]', '[{"Code":"de"}]', '[{"Code":"de"},{"Code":"de"},{"Code":"fr"}]', '[{"Code":"de"},{"Code":"f r"}]', '[{"Code":"en"},{"Code":"fr"}]'] as $bad) { [$m] = setup(['x'], ['Languages' => $bad]); same(202, $m->status, "languages $bad"); }
[$m, $a] = setup(['x']); $int = obj('var', 0, '', 5, 1); run($m); $fr = IPS_GetObjectIDByIdent('fr', $a);
$m->properties['Variables'] = json_encode([['VariableID' => $a], ['VariableID' => $int], ['VariableID' => 77], ['VariableID' => $fr]]); $m->ApplyChanges();
same(IS_ACTIVE, $m->status, 'valid variables continue'); same([$a], array_values(array_filter(array_keys($m->messages))), 'only the valid variable is watched'); check(str_contains($m->GetConfigurationForm(), 'is a translation itself'), 'warning in the form');
IPS_DeleteVariable($a); $m->timers['Run'] = 1; run($m); check(true, 'deleted source causes no error');
[$m, $a] = setup(['x']); obj('var', $a, 'fr', 7, 1); run($m); check(str_contains($m->values['LastError'], 'cannot be created'), 'ident used by another type');
[$m, $a] = setup(['x']); $failParent = true; $count = count($O); run($m); same($count, count($O), 'no orphan when the parent cannot be set');

// --- Form: the source language follows the edited list before it is applied
[$m] = setup([]); $list = array_values(array_filter($form = json_decode($m->GetConfigurationForm(), true)['elements'], static fn($x) => ($x['name'] ?? '') === 'Languages'))[0];
function IPS_RequestAction(int $id, string $ident, mixed $value): void { foreach ($GLOBALS['modules'] as $x) { if ($x->InstanceID === $id) { $x->RequestAction($ident, $value); } } }
foreach (['onAdd', 'onEdit', 'onDelete'] as $event) {
    $m->fields = []; (static function (int $id, array $Languages, string $SourceLanguage, string $code): void { eval($code); })($m->InstanceID, [['Code' => 'de', 'Name' => 'German', 'DeepL' => ''], ['Code' => 'it', 'Name' => 'Italian', 'DeepL' => ''], ['Code' => '', 'Name' => '', 'DeepL' => '']], 'de', $list[$event]);
    same([['caption' => 'de – German', 'value' => 'de'], ['caption' => 'it – Italian', 'value' => 'it']], json_decode($m->fields['SourceLanguage']['options'] ?? '', true), "$event updates the options");
}
$m->RequestAction('UpdateSourceOptions', json_encode(['Languages' => [['Code' => 'it', 'Name' => 'Italian']], 'Source' => 'de'])); same(['it', 'de'], array_column(json_decode($m->fields['SourceLanguage']['options'], true), 'value'), 'deleted source language stays selected');

// --- Script functions
[$m, $a] = setup(['x']); same('[French] Tag', $m->TranslateText('Tag', 'FR', '')['Text'], 'single text'); $m->TranslateText('Tag', 'fr', ''); same(1, count($calls), 'single text from the archive');
same(5, $m->TranslateText('Tag', 'it', '')['Status'], 'unknown language'); $handler = fail(500); same(3, $m->TranslateText('Neu', 'fr', '')['Status'], 'service error');
$handler = static fn() => ['code' => 200, 'json' => [], 'error' => '']; same(0, $m->TestConnection()['Status'], 'test Claude'); $m->properties['Provider'] = 'deepl'; same(0, $m->TestConnection()['Status'], 'test DeepL');

// --- Script functions: all languages, log and status
[$m] = setup([]); $r = $m->TranslateTextAll("Regen ab 15:00 Uhr\nSturm", 'Wetter');
same([0, ['fr' => "[French] Regen ab 15:00 Uhr\n[French] Sturm", 'en' => "[English] Regen ab 15:00 Uhr\n[English] Sturm"]], [$r['Status'], $r['Texts']], 'all languages');
same([1, 'Wetter'], [count($calls), claudeInput($calls[0]['body'])[0]['context']], 'one request with context'); same(1, count($m->log), 'usage logged'); check($m->values['LastRun'] > 0, 'last translation');
$r = $m->TranslateTextAll("Regen ab 9:30 Uhr", 'Wetter'); same(['[French] Regen ab 9:30 Uhr', 1, 1], [$r['Texts']['fr'], count($calls), count($m->log)], 'archive hit without request and log');
same(['fr' => '', 'en' => ''], $m->TranslateTextAll(' ', '')['Texts'], 'empty text');
$handler = static fn() => claude('{"translations":[{"id":0,"text":"Neige"}]}'); $r = $m->TranslateTextAll('Schnee', ''); same([4, ['fr' => 'Neige']], [$r['Status'], $r['Texts']], 'partial answer'); check($r['Message'] !== '' && $m->values['LastError'] === $r['Message'], 'error shown');
$handler = fail(529); $r = $m->TranslateTextAll('Hagel', ''); same([3, []], [$r['Status'], $r['Texts']], 'service error'); same(3, count($m->log), 'error logged'); same(0, $m->timers['Retry'], 'no retry');
$handler = 'service'; $m->TranslateText('Hagel', 'fr', ''); same(['', 4], [$m->values['LastError'], count($m->log)], 'TranslateText logs and clears the error');
$media[IPS_GetObjectIDByIdent('Archive', $m->InstanceID)] = 'x'; same(6, $m->TranslateTextAll('Hagel', '')['Status'], 'damaged archive');
[$m] = setup([]); $locks['TEXTR_Data_' . $m->InstanceID] = true; same(2, $m->TranslateTextAll('x', '')['Status'], 'lock timeout'); $m->properties['ClaudeKey'] = ''; same(1, $m->TranslateTextAll('x', '')['Status'], 'no key');
[$m, $a] = setup(['Hallo']); $handler = fail(401); $m->TranslateTextAll('x', ''); same(204, $m->status, 'rejected key is shown'); run($m); same(1, count($calls), 'variables are paused');
$handler = 'service'; $m->timers['Run'] = 0; $m->TranslateTextAll('x', ''); same([IS_ACTIVE, 1000], [$m->status, $m->timers['Run']], 'accepted key resumes the variables'); run($m); same('[French] Hallo', child($a, 'fr'), 'caught up');
[$m] = setup([], ['Provider' => 'deepl']); $r = $m->TranslateTextAll('Tag', ''); same([['fr' => '[FR] Tag', 'en' => '[EN-GB] Tag'], 2, 1], [$r['Texts'], count($calls), count($m->log)], 'DeepL: one request per language, one log entry');

// --- Numbers as variable values: rules
$P = static fn(string $t): string => (new TextPattern($t))->Pattern;
same('ab ⟦1:⟧ Uhr um ⟦2⟧ °C.', $P('ab 15:00 Uhr um 28 °C.'), 'time and temperature');
same('<t1>15:00</t1> Uhr, <n2>-3</n2> °C', (new TextPattern('15:00 Uhr, -3 °C'))->Marked, 'marked text with sign');
same('⟦1⟧-⟦2⟧ km/h, ⟦3⟧mm', $P('15-17 km/h, 28mm'), 'range and attached unit');
same('⟦1,⟧ mm / ⟦2,<⟧ mm', $P('2,5 mm / 0,5 mm'), 'decimals, below 2 separately');
same('⟦1.3⟧ m am ⟦2..⟧', $P('2.500 m am 26.12.2026'), 'thousands and date');
foreach (['1 Grad', '0 Grad', 'PM10', 'A1.5', 'COVID-19', '3D', '1.5x', '%2', '{2}', '&#39;', '<font size="3">28</font>', '⟦2⟧ 28'] as $t) { same($t, $P($t), "unchanged: $t"); }
$L = static fn(string $t, string $a): array => (new TextPattern($t))->Learn($a);
same(['28 °C from 15:00', '⟦2⟧ °C from ⟦1⟧'], $L('ab 15:00 bei 28 °C', '<n2>28</n2> °C from <t1>15:00</t1>'), 'other order');
same(['2.5 mm', '⟦1.⟧ mm'], $L('2,5 mm', '<n1>2.5</n1> mm'), 'decimal mark'); same('7.3 mm', (new TextPattern('7,3 mm'))->Fill('⟦1.⟧ mm'), 'filled with decimal point');
same('26.12.2026', (new TextPattern('26.12.2026'))->Fill('⟦1,⟧'), 'dates keep their separators');
same('15h', $L('15 Uhr', '<n1>15</n1>h')[0], 'unit after the value'); same('⟦1⟧h', $L('15 Uhr', '<n1>15</n1>h')[1], 'unit gives a template');
foreach (['<t1>3 PM</t1>' => '3 PM', '3 PM' => '3 PM', '<t1>15:00</t1> <t1>15:00</t1>' => '15:00 15:00', '<t1>15:00</t1> (3 PM)' => '15:00 (3 PM)', '<t1>15:00' => '15:00', '<t1>15:00</t1><n2>4</n2>' => '15:004'] as $a => $plain) { same([$plain, null], $L('15:00', $a), "no template: $a"); }
same(['26th December', null], $L('26. Dezember', '<n1>26</n1>th December'), 'ordinal');

// --- Numbers as variable values: module
[$m, $a] = setup(['Teilweise bewölkt mit Regen ab 15:00 Uhr bei Temperaturen um 28 °C.']); run($m);
same('Teilweise bewölkt mit Regen ab <t1>15:00</t1> Uhr bei Temperaturen um <n2>28</n2> °C.', claudeInput($calls[0]['body'])[0]['text'], 'real values are sent marked');
same('[French] Teilweise bewölkt mit Regen ab 15:00 Uhr bei Temperaturen um 28 °C.', child($a, 'fr'), 'marks removed');
SetValue($a, 'Teilweise bewölkt mit Regen ab 9:30 Uhr bei Temperaturen um -4 °C.'); same('[French] Teilweise bewölkt mit Regen ab 9:30 Uhr bei Temperaturen um -4 °C.', child($a, 'fr'), 'other values at once');
same([1, 1], [count($calls), count(archive($m))], 'no request, one entry');
SetValue($a, 'Teilweise bewölkt mit Regen ab 9:30 Uhr bei Temperaturen um 1 °C.'); same(1000, $m->timers['Run'], '1 needs its own translation');
[$m, $a] = setup(['um 15:00 Uhr']); $handler = static fn() => claude('{"translations":[{"id":0,"text":"à <t1>15:00</t1>"},{"id":1,"text":"at <t1>3 PM</t1>"}]}'); run($m);
same(['à 15:00', 'at 3 PM'], [child($a, 'fr'), child($a, 'en')], 'converted value is written'); $handler = 'service'; SetValue($a, 'um 16:00 Uhr'); run($m);
same('à 16:00', child($a, 'fr'), 'French from the pattern'); same(['English'], array_column(claudeInput($calls[1]['body'])[0]['translations'], 'language'), 'only English is requested again');
[$m, $a] = setup(['um 15:00 Uhr']); same('[French] um 15:00 Uhr', $m->TranslateText('um 15:00 Uhr', 'fr', '')['Text'], 'single text'); same('[French] um 16:15 Uhr', $m->TranslateText('um 16:15 Uhr', 'fr', '')['Text'], 'single text from the pattern'); same(1, count($calls), 'one request');
[$m, $a, $b] = setup(['Regen & Wind > 80 km/h ab 15:00', 'Sturm & Regen'], ['Provider' => 'deepl']); run($m);
$xml = array_values(array_filter($calls, static fn($c) => isset($c['body']['tag_handling']))); same(2, count($xml), 'marked texts are separate requests');
same(['Regen &amp; Wind &gt; <n1>80</n1> km/h ab <t2>15:00</t2>'], $xml[0]['body']['text'], 'valid XML'); same(['t2'], $xml[0]['body']['ignore_tags'], 'times are protected'); same('v2', $xml[0]['body']['tag_handling_version'], 'fixed version');
same(['[FR] Regen & Wind > 80 km/h ab 15:00', '[FR] Sturm & Regen'], [child($a, 'fr'), child($b, 'fr')], 'entities decoded, plain text untouched');

// --- Line by line
[$m, $a] = setup(["Sturm\r\n  Frost\n\n---\nSturm\n"]); run($m);
same("[French] Sturm\r\n  [French] Frost\n\n---\n[French] Sturm\n", child($a, 'fr'), 'line breaks and indentation stay'); same(2, count(claudeInput($calls[0]['body'])), 'each line once, no request for ---');
SetValue($a, "Frost\nSturm"); same("[French] Frost\n[French] Sturm", child($a, 'fr'), 'known lines in another order'); same(1, count($calls), 'no request');
SetValue($a, "Frost\nNebel"); run($m); same(['Nebel'], array_column(claudeInput($calls[1]['body']), 'text'), 'only the new line is requested');
$handler = static fn() => claude('{"translations":[{"id":0,"text":"Neige"}]}'); SetValue($a, "Schnee\nHagel"); run($m); same("[French] Frost\n[French] Nebel", child($a, 'fr'), 'no half translated text');
$handler = 'service'; run($m); $m->ApplyChanges(); run($m); same("Neige\n[French] Hagel", child($a, 'fr'), 'completed, first line from the archive');
$m->properties['LineByLine'] = false; $m->ApplyChanges(); run($m); same("[French] Schnee\nHagel", child($a, 'fr'), 'as a whole');

// --- Packets
$texts = array_map(static fn($i) => "Text $i", range(1, 45)); [$m] = setup($texts); run($m); same(3, count($calls), '90 translations in packets of 40'); same('[French] Text 45', child(array_key_last(array_filter($O, static fn($o) => $o['value'] === 'Text 45')), 'fr'), 'last one');
[$m] = setup($texts + [99 => str_repeat('x', 70000)], ['Provider' => 'deepl']); run($m); check(max(array_map(static fn($c) => count($c['body']['text']), $calls)) <= 50 && $m->values['LastError'] === '', 'DeepL packets');

// --- Every text of module, service and form has a German translation
$de = json_decode(file_get_contents(__DIR__ . '/../TextTranslator/locale.json'), true)['translations']['de'];
$src = file_get_contents(__DIR__ . '/../TextTranslator/module.php'); preg_match_all("/this->Translate\('((?:[^'\\\\]|\\\\.)*)'\)/", $src, $x); $need = $x[1];
$svc = file_get_contents(__DIR__ . '/../libs/TranslationService.php'); preg_match_all("/\[\s*'([A-Z][^':]* [^']*)'/", $svc, $x); $need = array_merge($need, $x[1]);
$form = json_decode(file_get_contents(__DIR__ . '/../TextTranslator/form.json'), true); array_walk_recursive($form, static function ($v, $k) use (&$need) { if (in_array($k, ['caption', 'confirm'], true)) { $need[] = $v; } });
same([], array_values(array_diff(array_unique($need), array_keys($de))), 'missing in locale.json'); same([], array_values(array_diff(array_keys($de), $need)), 'unused in locale.json');

$all = json_decode(file_get_contents(__DIR__ . '/../TextTranslator/locale.json'), true)['translations']; same(['en', 'de', 'fr', 'pt'], array_keys($all), 'languages'); same(array_keys($all['en']), array_values($all['en']), 'English maps to itself');
foreach ($all as $code => $texts) {
    same(array_keys($de), array_keys($texts), "same keys: $code");
    foreach ($texts as $key => $text) { preg_match_all('/%[sd]/', $key, $x); preg_match_all('/%[sd]/', $text, $y); if ($x !== $y || trim($text) === '') { check(false, "placeholders $code: $key"); } }
}

echo "$checks checks, $failed failed\n"; exit($failed > 0 ? 1 : 0);
