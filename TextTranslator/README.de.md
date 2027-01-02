# TextTranslator

[English](README.md) · [Deutsch](README.de.md) · [Français](README.fr.md) · [Português (Brasil)](README.pt.md)

TextTranslator übersetzt den Inhalt von String-Variablen in mehrere Sprachen,
sobald er sich ändert. Die Übersetzung macht Claude von Anthropic oder DeepL.
Bereits übersetzte Texte kommen aus einem Archiv und kosten nichts mehr.

## Inhaltsverzeichnis

1. [Voraussetzungen](#1-voraussetzungen)
2. [Einrichtung](#2-einrichtung)
3. [Konfiguration](#3-konfiguration)
4. [Übersetzungsvariablen](#4-übersetzungsvariablen)
5. [Kontext](#5-kontext)
6. [Archiv](#6-archiv)
7. [Ablauf und Fehler](#7-ablauf-und-fehler)
8. [Scriptfunktionen](#8-scriptfunktionen)
9. [Datenschutz und Kosten](#9-datenschutz-und-kosten)
10. [Änderungen](#10-änderungen)

## 1. Voraussetzungen

- IP-Symcon ab Version 8.1
- Ein API-Schlüssel von Anthropic (Claude) oder von DeepL

## 2. Einrichtung

1. Instanz «TextTranslator» anlegen.
2. Dienst wählen und API-Schlüssel eintragen.
3. Sprachen und Quellsprache festlegen.
4. Die zu übersetzenden String-Variablen in die Liste aufnehmen und übernehmen. Ohne Variablen dient die Instanz nur den [Scriptfunktionen](#8-scriptfunktionen).

Die vorhandenen Texte werden sofort übersetzt.

## 3. Konfiguration

| Einstellung | Bedeutung |
|---|---|
| Übersetzungsdienst | Claude oder DeepL |
| Claude: Modell | Opus 5.6 (beste Qualität), Sonnet 5.6 oder Haiku 5.5 (günstigstes) |
| Claude: Zusätzliche Anweisungen | Gelten für alle Texte, z. B. Anrede und Rechtschreibung |
| DeepL: Anrede | Förmlich, vertraut oder Standard von DeepL |
| Sprachen | Alle Sprachen einschliesslich der Quellsprache: Code, Name und DeepL-Code. Der Name darf eine Variante nennen, z. B. `German (Switzerland)`; er geht an Claude und wird zum Namen der Übersetzungsvariable. Der DeepL-Code ist nötig, wo DeepL eine Variante verlangt, z. B. `EN-GB`; leer heisst der Code selbst. |
| Quellsprache | Sprache der Originaltexte |
| Zu übersetzende Variablen | Nur String-Variablen. Die Liste darf leer sein. |
| Eine Variable pro Sprache | Siehe [Übersetzungsvariablen](#4-übersetzungsvariablen) |
| Jede Zeile einzeln übersetzen | Standard. Jede Zeile hat ihren eigenen Archiveintrag, siehe [Archiv](#6-archiv). Ausschalten, wenn Sätze über mehrere Zeilen laufen. |
| Verzögerung | Wartezeit nach der letzten Änderung. Mehrere rasche Änderungen ergeben so nur eine Anfrage. |
| Maximale Anzahl Texte im Archiv | Darüber fallen die am längsten unbenutzten Texte weg |

Schaltflächen:

- **Verbindung testen** prüft den API-Schlüssel.
- **Jetzt übersetzen** bearbeitet alle Variablen, auch unveränderte.
- **Archivgrösse** zeigt Anzahl Texte und Grösse.
- **Archiv leeren** löscht alle archivierten Übersetzungen.
- **Aufräumen** löscht Übersetzungsvariablen, die nicht mehr zur Konfiguration passen.

## 4. Übersetzungsvariablen

Die Übersetzungen liegen **unterhalb** der übersetzten Variable.

- **Eine Variable pro Sprache** (Standard): Der Ident ist der Sprachcode. Idents erlauben keinen Bindestrich, aus `pt-BR` wird `pt_BR`.
- **Eine Variable mit JSON:** Der Ident ist `translated`, der Inhalt z. B. `{"fr":"Bonjour","pt-BR":"Bom dia"}`.

```php
// Französische Übersetzung der Variable 12345
echo GetValue(IPS_GetObjectIDByIdent('fr', 12345));
```

Name und Position der Variablen dürfen geändert werden, der Ident nicht. Den
Inhalt überschreibt das Modul bei der nächsten Übersetzung.

Wird eine Sprache entfernt oder die Art der Ablage umgestellt, bleiben die alten
Variablen bestehen, bis man **Aufräumen** drückt. Gelöscht werden nur Variablen,
die diese Instanz selbst angelegt hat. Variablen mit einem Link, einem Ereignis
oder untergeordneten Objekten bleiben. Verwendungen in Skripten erkennt das Modul nicht.

## 5. Kontext

Was im Feld **Info** der übersetzten Variable steht, erhält der Dienst als
Kontext, z. B. «Meldung der Heizungsanlage, «Bank» meint die Sitzbank».
Claude befolgt darin auch Anweisungen wie «höchstens 30 Zeichen». Für DeepL ist
der Kontext nur eine Verständnishilfe.

Ein geänderter Kontext wirkt bei der nächsten Änderung des Textes oder über
**Jetzt übersetzen**.

## 6. Archiv

Jede Übersetzung wird in einem versteckten Medienobjekt unterhalb der Instanz
gespeichert. Erscheint derselbe Text mit demselben Kontext wieder, wird er sofort
und ohne Dienst übersetzt.

- Ein Wechsel des Dienstes, des Modells, der Anrede oder der zusätzlichen Anweisungen ändert archivierte Übersetzungen nicht. Dafür **Archiv leeren** und dann **Jetzt übersetzen**.
- Unabhängig von der Anzahl Texte ist das Archiv auf rund 4 MB begrenzt.

### Zahlen

Zahlen, Uhrzeiten und Daten gelten als variable Werte. Nach der Übersetzung von
«Regen ab 15:00 Uhr bei 28 °C» braucht «Regen ab 9:30 Uhr bei 17 °C» keinen
Dienst mehr: Das Modul setzt die neuen Werte selbst ein.

- 0 und 1 gehören zum Text, weil sich andere Wörter danach richten («1 degré», «2 degrés»). Sie ergeben einen eigenen Eintrag.
- Ganze Zahlen und Dezimalzahlen (28 und 27,5) ergeben ebenfalls getrennte Einträge.
- Zahlen in Namen (PM10, 3D) sowie Texte mit `<`, z. B. HTML, bleiben unverändert.
- Formt der Dienst einen Wert um (15:00 zu «3 PM»), gilt die Übersetzung nur für genau diesen Text.
- Für Sprachen mit mehreren Mehrzahlformen, z. B. Polnisch oder Russisch, ist das Verfahren nicht geeignet.

### Zeilen

Bei Texten mit mehreren Meldungen kommt jede auf eine eigene Zeile (`PHP_EOL`).
Dann geht nur eine neue Meldung an den Dienst, egal in welcher Reihenfolge und
Kombination die übrigen erscheinen:

```php
SetValue(12345, implode(PHP_EOL, $Warnungen));
```

Zeilenumbrüche und Einrückungen bleiben erhalten. JSON ist als Quelltext nicht geeignet.

## 7. Ablauf und Fehler

- Bis die neue Übersetzung da ist, bleibt die alte stehen, auch wenn der Dienst ausfällt.
- Ein leerer Text leert auch die Übersetzungen.
- Bei vorübergehenden Fehlern (keine Verbindung, Überlastung) folgt nach 15 Minuten ein neuer Versuch.
- Wird der API-Schlüssel abgelehnt, pausieren die Anfragen, bis die Konfiguration übernommen wird.
- Ist das Archiv nicht lesbar, wird es nicht überschrieben. Die Instanz zeigt einen Fehler, bis die Datei wiederhergestellt oder das Archiv geleert ist.
- Änderungen, während Symcon nicht lief, werden beim Start nachgeholt.

Die Variable «Letzter Fehler» ist leer, wenn alles gut ging. Der Verbrauch
(Tokens oder Zeichen) steht im Meldungsprotokoll. Beides gilt auch für Anfragen
der Scriptfunktionen; Treffer im Archiv erscheinen dort nicht.

## 8. Scriptfunktionen

Alle Funktionen liefern ein Array mit `Status` (0 = OK) und `Message`.

| Funktion | Ergebnis |
|---|---|
| `TEXTR_TranslateAll($id)` | Übersetzt alle Variablen sofort. `Variables` (geschrieben), `Requested` (vom Dienst übersetzt) |
| `TEXTR_TranslateText($id, $Text, $Target, $Context)` | Übersetzt einen einzelnen Text, ebenfalls mit Archiv. `$Context` darf leer sein. `Text` |
| `TEXTR_TranslateTextAll($id, $Text, $Context)` | Übersetzt einen Text in alle Sprachen, mit Claude in einer einzigen Anfrage. `Texts` (Sprachcode => Übersetzung) |
| `TEXTR_TestConnection($id)` | Prüft den API-Schlüssel |
| `TEXTR_GetArchiveInfo($id)` | `Texts`, `Bytes` |
| `TEXTR_ClearArchive($id)` | Leert das Archiv |
| `TEXTR_CleanUp($id)` | Löscht nicht mehr benötigte Übersetzungsvariablen. `Deleted`, `Kept` |

```php
$r = TEXTR_TranslateTextAll(12345, 'Regen ab 15:00 Uhr', 'Wetterprognose');
echo $r['Texts']['fr'] ?? $r['Message'];
```

Konnte der Dienst nur einen Teil der Sprachen übersetzen, ist der Status 4, und
die übrigen fehlen in `Texts`. Einen neuen Versuch macht das Modul bei diesen
Funktionen nicht selbst.

| Status | Bedeutung |
|---:|---|
| 0 | OK |
| 1 | Ungültige Konfiguration |
| 2 | Es läuft bereits eine Übersetzung |
| 3 | Fehler des Übersetzungsdienstes |
| 4 | Teilweise übersetzt, `Message` nennt die Fehler |
| 5 | Ungültiges Argument |
| 6 | Archiv nicht lesbar oder nicht schreibbar |

## 9. Datenschutz und Kosten

Texte und Kontext gehen an Anthropic oder DeepL. **Keine Variablen mit
persönlichem oder vertraulichem Inhalt auswählen.** Für Aufbewahrung und Nutzung
gelten die Bedingungen des gewählten Dienstes.

Die Kosten trägt der Inhaber des API-Schlüssels. Claude verrechnet Tokens, DeepL
die Zeichen des Quelltextes pro Zielsprache.

API-Schlüssel und Archiv stehen im Klartext in der Symcon-Installation und in
deren Backups.

## 10. Änderungen

**1.0 Build 5:** Neue Sprachen stehen sofort als Quellsprache zur Auswahl. Oberfläche und Dokumentation auf Französisch und brasilianischem Portugiesisch.

**1.0 Build 4:** Neue Funktion `TEXTR_TranslateTextAll`. Anfragen der Scriptfunktionen stehen im Meldungsprotokoll und in den Statusvariablen.

**1.0 Build 3:** Die Liste der Variablen darf leer sein.

**1.0 Build 2:** Zahlen als variable Werte, Übersetzung Zeile für Zeile.

**1.0 Build 1:** Erstveröffentlichung.
