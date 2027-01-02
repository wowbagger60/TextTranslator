# TextTranslator

[English](README.md) · [Deutsch](README.de.md) · [Français](README.fr.md) · [Português (Brasil)](README.pt.md)

TextTranslator translates the content of string variables into several languages
whenever it changes. The translation is made by Claude from Anthropic or by
DeepL. Texts translated before are taken from an archive at no cost.

## Contents

1. [Requirements](#1-requirements)
2. [Setup](#2-setup)
3. [Configuration](#3-configuration)
4. [Translation variables](#4-translation-variables)
5. [Context](#5-context)
6. [Archive](#6-archive)
7. [Operation and errors](#7-operation-and-errors)
8. [Script functions](#8-script-functions)
9. [Privacy and costs](#9-privacy-and-costs)
10. [Changes](#10-changes)

## 1. Requirements

- IP-Symcon 8.1 or later
- An API key from Anthropic (Claude) or DeepL

## 2. Setup

1. Create an instance of "TextTranslator".
2. Select the service and enter its API key.
3. Define the languages and the source language.
4. Add the string variables to translate to the list and apply. Without variables, the instance only serves the [script functions](#8-script-functions).

The existing texts are translated at once.

## 3. Configuration

| Setting | Meaning |
|---|---|
| Translation service | Claude or DeepL |
| Claude: Model | Opus 5.6 (best quality), Sonnet 5.6 or Haiku 5.5 (lowest cost) |
| Claude: Additional instructions | Apply to all texts, e.g. form of address and spelling |
| DeepL: Form of address | Formal, informal or the DeepL default |
| Languages | All languages including the source language: code, name and DeepL code. The name may name a variant, e.g. `German (Switzerland)`; it is sent to Claude and becomes the name of the translation variable. The DeepL code is needed where DeepL requires a variant, e.g. `EN-GB`; empty means the code itself. |
| Source language | Language of the original texts |
| Variables to translate | String variables only. The list may be empty. |
| One variable per language | See [Translation variables](#4-translation-variables) |
| Translate each line separately | Default. Each line has its own archive entry, see [Archive](#6-archive). Switch it off if sentences run over several lines. |
| Delay | Waiting time after the last change, so that several quick changes cause only one request |
| Maximum number of texts in the archive | Beyond it, the texts not used for the longest time are dropped |

Buttons:

- **Test connection** checks the API key.
- **Translate now** processes all variables, including unchanged ones.
- **Archive size** shows the number of texts and the size.
- **Clear archive** deletes all archived translations.
- **Clean up** deletes translation variables that no longer match the configuration.

## 4. Translation variables

The translations are stored **below** the translated variable.

- **One variable per language** (default): the ident is the language code. Idents do not allow hyphens, so `pt-BR` becomes `pt_BR`.
- **One variable with JSON:** the ident is `translated`, the content e.g. `{"fr":"Bonjour","pt-BR":"Bom dia"}`.

```php
// French translation of variable 12345
echo GetValue(IPS_GetObjectIDByIdent('fr', 12345));
```

Name and position of the variables may be changed, the ident may not. The
module overwrites the content with the next translation.

When a language is removed or the kind of storage is changed, the old variables
remain until **Clean up** is pressed. Only variables created by this instance are
deleted. Variables with a link, an event or objects below them are kept. The
module does not detect their use in scripts.

## 5. Context

The service receives the **info** field of the translated variable as context,
e.g. "Message of the heating system". Claude also follows instructions in it,
such as "at most 30 characters". For DeepL the context only helps to understand
the text.

A changed context takes effect with the next change of the text or with
**Translate now**.

## 6. Archive

Every translation is stored in a hidden media object below the instance. When the
same text appears again with the same context, it is translated at once and
without the service.

- Changing the service, model, form of address or additional instructions does not change archived translations. For that, use **Clear archive** and then **Translate now**.
- Whatever the number of texts, the archive is limited to about 4 MB.

### Numbers

Numbers, times and dates are variable values. Once "Rain from 15:00 at 28 °C" has
been translated, "Rain from 9:30 at 17 °C" no longer needs the service: the
module inserts the new values itself.

- 0 and 1 are part of the text because other words depend on them ("1 degree", "2 degrees"). They result in an entry of their own.
- Integers and decimals (28 and 27.5) result in separate entries, too.
- Numbers in names (PM10, 3D) and texts with `<`, e.g. HTML, remain unchanged.
- If the service converts a value (15:00 to "3 PM"), the translation is only used for exactly this text.
- The method is not suitable for languages with several plural forms, e.g. Polish or Russian.

### Lines

In texts with several messages, put each one on its own line (`PHP_EOL`). Then
only a new message is sent to the service, whatever the order and combination of
the others:

```php
SetValue(12345, implode(PHP_EOL, $Warnings));
```

Line breaks and indentation are kept. JSON is not suitable as source text.

## 7. Operation and errors

- The old translation remains until the new one is available, also when the service fails.
- An empty text empties the translations, too.
- After temporary errors (no connection, overload) the module tries again after 15 minutes.
- If the API key is rejected, requests are paused until the configuration is applied.
- If the archive cannot be read, it is not overwritten. The instance shows an error until the file is restored or the archive is cleared.
- Changes made while Symcon was not running are caught up at the start.

The variable "Last error" is empty when everything went well. The usage (tokens
or characters) is written to the message log. Both include requests of the script
functions; hits in the archive do not appear there.

## 8. Script functions

All functions return an array with `Status` (0 = OK) and `Message`.

| Function | Result |
|---|---|
| `TEXTR_TranslateAll($id)` | Translates all variables now. `Variables` (written), `Requested` (translated by the service) |
| `TEXTR_TranslateText($id, $Text, $Target, $Context)` | Translates a single text, also using the archive. `$Context` may be empty. `Text` |
| `TEXTR_TranslateTextAll($id, $Text, $Context)` | Translates a text into all languages, with Claude in a single request. `Texts` (language code => translation) |
| `TEXTR_TestConnection($id)` | Checks the API key |
| `TEXTR_GetArchiveInfo($id)` | `Texts`, `Bytes` |
| `TEXTR_ClearArchive($id)` | Clears the archive |
| `TEXTR_CleanUp($id)` | Deletes translation variables no longer needed. `Deleted`, `Kept` |

```php
$r = TEXTR_TranslateTextAll(12345, 'Rain from 15:00', 'Weather forecast');
echo $r['Texts']['fr'] ?? $r['Message'];
```

If the service could translate only some of the languages, the status is 4 and
the others are missing in `Texts`. The module does not retry by itself for these
functions.

| Status | Meaning |
|---:|---|
| 0 | OK |
| 1 | Invalid configuration |
| 2 | A translation is already running |
| 3 | Error of the translation service |
| 4 | Partly translated, `Message` lists the errors |
| 5 | Invalid argument |
| 6 | Archive cannot be read or written |

## 9. Privacy and costs

Texts and context are sent to Anthropic or DeepL. **Do not select variables with
personal or confidential content.** Retention and use are subject to the terms
of the selected service.

The costs are borne by the owner of the API key. Claude charges tokens, DeepL
the characters of the source text per target language.

API keys and archive are stored as plain text in the Symcon installation and in
its backups.

## 10. Changes

**1.0 Build 5:** New languages can be selected as source language at once. Interface and documentation in French and Brazilian Portuguese.

**1.0 Build 4:** New function `TEXTR_TranslateTextAll`. Requests of the script functions appear in the message log and the status variables.

**1.0 Build 3:** The list of variables may be empty.

**1.0 Build 2:** Numbers as variable values, translation line by line.

**1.0 Build 1:** Initial release.
