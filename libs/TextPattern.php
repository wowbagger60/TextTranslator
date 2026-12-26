<?php declare(strict_types=1);

namespace Cassanis\TextTranslator;

/**
 * A text whose numbers are variable values: "ab 15:00 Uhr um 28 °C" and
 * "ab 9:30 Uhr um 17 °C" share the pattern "ab ⟦1:⟧ Uhr um ⟦2⟧ °C", so one
 * translation serves both.
 *
 * The service gets the real text with marked values (Marked), which it can
 * translate better than bare placeholders. Learn() turns its answer into a
 * template, Fill() inserts the values of the current text.
 *
 * 0 and 1 stay part of the text, because other words depend on them ("1 degree").
 */
class TextPattern
{
    // Units that may directly follow a number (28mm). Other letters make it part of a name (3D).
    private const UNIT = '(?:mm|cm|km|m|h|min|s|hPa|mbar|kn|kt|l|kg|g|W|kW|kWh|V|A|K|C)(?![\p{L}\p{N}])';

    /** Text with placeholders. They also name the format, as 28 and 27,5 may need different treatment. */
    public readonly string $Pattern;
    /** Text for the service, e.g. "ab <t1>15:00</t1> Uhr um <n2>28</n2> °C". */
    public readonly string $Marked;
    /** Values by number, starting with 1. */
    public readonly array $Values;

    /** Numbers that stayed part of the text. */
    private array $Fixed;
    /** Numbers of the values directly followed by a letter. */
    private array $Attached;

    public function __construct(string $Text)
    {
        $Values = [];
        $Attached = [];
        $Pattern = '';
        $Marked = '';
        $Rest = '';
        $Offset = 0;
        // Numbers in HTML may be attributes; the brackets are the placeholders themselves.
        $Found = str_contains($Text, '<') || str_contains($Text, '⟦') ? [] : self::Find($Text);
        foreach ($Found as [$Value, $Position]) {
            $Number = count($Values) + 1;
            $Before = substr($Text, $Offset, $Position - $Offset);
            $Tag = (str_contains($Value, ':') ? 't' : 'n') . $Number;
            $Pattern .= $Before . '⟦' . $Number . self::Format($Value) . '⟧';
            $Marked .= $Before . "<$Tag>$Value</$Tag>";
            $Rest .= $Before . ' ';
            $Values[$Number] = $Value;
            $Offset = $Position + strlen($Value);
            if (preg_match('/^\p{L}/u', substr($Text, $Offset)) === 1) {
                $Attached[] = $Number;
            }
        }
        $Tail = substr($Text, $Offset);
        $this->Pattern = $Pattern . $Tail;
        $this->Marked = $Marked . $Tail;
        $this->Values = $Values;
        $this->Fixed = self::Numbers($Rest . $Tail);
        $this->Attached = $Attached;
    }

    /**
     * Result: [translation without marks, template or null]. There is no template
     * if the translation is only right for these values, e.g. "3 PM" or "26th".
     */
    public function Learn(string $Answer): array
    {
        $Mark = '/<([nt]\d+)>(.*?)<\/\1>/su';
        $Plain = (string)preg_replace('/<\/?[nt]\d+>/', '', $Answer);
        if (count($this->Values) === 0 || str_contains($Answer, '⟦') || !preg_match_all($Mark, $Answer, $Matches)) {
            return [$Plain, null];
        }
        $Numbers = array_map(static fn(string $Tag): int => (int)substr($Tag, 1), $Matches[1]);
        sort($Numbers);
        $Rest = (string)preg_replace($Mark, ' ', $Answer);
        if ($Numbers !== array_keys($this->Values)
            || preg_match('/<\/?[nt]\d+>/', $Rest) === 1
            // A new number outside the marks repeats or converts one of the values.
            || count(array_diff(self::Numbers($Rest), $this->Fixed)) > 0) {
            return [$Plain, null];
        }
        // A letter directly after a value is an ordinal (26th) unless it is a unit.
        preg_match_all('/<\/[nt](\d+)>(?=\p{L})(?!' . self::UNIT . ')/u', $Answer, $Suffixes);
        if (count(array_diff(array_map('intval', $Suffixes[1]), $this->Attached)) > 0) {
            return [$Plain, null];
        }
        $Valid = true;
        $Template = preg_replace_callback($Mark, function (array $Match) use (&$Valid): string {
            $Number = (int)substr($Match[1], 1);
            foreach (['', '.', ','] as $Separator) {
                if (self::Separate($this->Values[$Number], $Separator) === $Match[2]) {
                    return '⟦' . $Number . $Separator . '⟧';
                }
            }
            $Valid = false;
            return '';
        }, $Answer);
        return [$Plain, $Valid && is_string($Template) ? $Template : null];
    }

    /** Inserts the values of this text into a template made by Learn(). */
    public function Fill(string $Template): string
    {
        return (string)preg_replace_callback(
            '/⟦(\d+)([.,]?)⟧/u',
            fn(array $Match): string => self::Separate($this->Values[(int)$Match[1]] ?? '', $Match[2]),
            $Template
        );
    }

    /** Values with their byte position. Times, dates, decimals and a sign belong to the value. */
    private static function Find(string $Text): array
    {
        $Expression = '/(?<![\p{L}\p{N}_%#{&])(?<!\d[.,:\'’])(?<!\p{L}-)'
            . '(?:(?<![^\s(])[-−+])?(?>\d+(?:[.,:\'’]\d+)*)'
            . '(?=[^\p{L}\p{N}_]|$|' . self::UNIT . ')/u';
        if (!preg_match_all($Expression, $Text, $Matches, PREG_OFFSET_CAPTURE)) {
            return [];
        }
        return array_values(array_filter($Matches[0], static fn(array $Match): bool => preg_match('/^\D*0*[01]$/', $Match[0]) !== 1));
    }

    /**
     * Format of a value: its separators, "3" for three digits after the last one
     * (1.500 may be 1500) and "<" for decimals below 2 (singular in French).
     */
    private static function Format(string $Value): string
    {
        $Separators = (string)preg_replace('/[-−+\d]/u', '', $Value);
        if ($Separators !== '.' && $Separators !== ',') {
            return $Separators;
        }
        return $Separators
            . (preg_match('/[.,]\d{3}$/', $Value) === 1 ? '3' : '')
            . (preg_match('/^\D*0*[01][.,]/', $Value) === 1 ? '<' : '');
    }

    /** Replaces the decimal mark; values with several separators stay as they are. */
    private static function Separate(string $Value, string $Separator): string
    {
        return $Separator !== '' && preg_match('/^\D*\d+[.,]\d+$/', $Value) === 1 ? strtr($Value, '.,', $Separator . $Separator) : $Value;
    }

    private static function Numbers(string $Text): array
    {
        preg_match_all('/\d+/', $Text, $Matches);
        return $Matches[0];
    }
}
