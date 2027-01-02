# TextTranslator

[English](README.md) · [Deutsch](README.de.md) · [Français](README.fr.md) · [Português (Brasil)](README.pt.md)

TextTranslator traduit le contenu de variables de type chaîne en plusieurs
langues dès qu’il change. La traduction est effectuée par Claude d’Anthropic ou
par DeepL. Les textes déjà traduits proviennent d’une archive et ne coûtent plus rien.

## Sommaire

1. [Prérequis](#1-prérequis)
2. [Mise en service](#2-mise-en-service)
3. [Configuration](#3-configuration)
4. [Variables de traduction](#4-variables-de-traduction)
5. [Contexte](#5-contexte)
6. [Archive](#6-archive)
7. [Fonctionnement et erreurs](#7-fonctionnement-et-erreurs)
8. [Fonctions de script](#8-fonctions-de-script)
9. [Confidentialité et coûts](#9-confidentialité-et-coûts)
10. [Modifications](#10-modifications)

## 1. Prérequis

- IP-Symcon 8.1 ou version ultérieure
- Une clé API d’Anthropic (Claude) ou de DeepL

## 2. Mise en service

1. Créer une instance « TextTranslator ».
2. Choisir le service et saisir sa clé API.
3. Définir les langues et la langue source.
4. Ajouter à la liste les variables de type chaîne à traduire, puis appliquer. Sans variables, l’instance sert uniquement aux [fonctions de script](#8-fonctions-de-script).

Les textes existants sont traduits immédiatement.

## 3. Configuration

| Paramètre | Signification |
|---|---|
| Service de traduction | Claude ou DeepL |
| Claude : Modèle | Opus 5.6 (meilleure qualité), Sonnet 5.6 ou Haiku 5.5 (le moins cher) |
| Claude : Instructions supplémentaires | Valables pour tous les textes, p. ex. tutoiement ou vouvoiement et orthographe |
| DeepL : Tutoiement ou vouvoiement | Formel, informel ou réglage par défaut de DeepL |
| Langues | Toutes les langues, y compris la langue source : code, nom et code DeepL. Le nom peut indiquer une variante, p. ex. `German (Switzerland)` ; il est transmis à Claude et devient le nom de la variable de traduction. Le code DeepL est nécessaire lorsque DeepL exige une variante, p. ex. `EN-GB` ; vide, il correspond au code lui-même. |
| Langue source | Langue des textes originaux |
| Variables à traduire | Uniquement des variables de type chaîne. La liste peut être vide. |
| Une variable par langue | Voir [Variables de traduction](#4-variables-de-traduction) |
| Traduire chaque ligne séparément | Activé par défaut. Chaque ligne a sa propre entrée, voir [Archive](#6-archive). À désactiver si des phrases s’étendent sur plusieurs lignes. |
| Délai après la dernière modification | Temps d’attente. Plusieurs modifications rapprochées ne donnent ainsi lieu qu’à une seule requête. |
| Nombre maximal de textes dans l’archive | Au-delà, les textes inutilisés depuis le plus longtemps sont supprimés |

Boutons :

- **Tester la connexion** vérifie la clé API.
- **Traduire maintenant** traite toutes les variables, même inchangées.
- **Taille de l’archive** affiche le nombre de textes et la taille.
- **Vider l’archive** supprime toutes les traductions archivées.
- **Nettoyer** supprime les variables de traduction qui ne correspondent plus à la configuration.

## 4. Variables de traduction

Les traductions sont placées **sous** la variable traduite.

- **Une variable par langue** (par défaut) : l’ident est le code de langue. Les idents n’acceptent pas le trait d’union, `pt-BR` devient donc `pt_BR`.
- **Une seule variable en JSON :** l’ident est `translated`, le contenu p. ex. `{"fr":"Bonjour","pt-BR":"Bom dia"}`.

```php
// Traduction française de la variable 12345
echo GetValue(IPS_GetObjectIDByIdent('fr', 12345));
```

Le nom et la position des variables peuvent être modifiés, mais pas l’ident. Le
module remplace le contenu à la prochaine traduction.

Si une langue est retirée ou si le mode de stockage change, les anciennes
variables sont conservées jusqu’à ce que l’on appuie sur **Nettoyer**. Seules les
variables créées par cette instance sont supprimées. Celles qui ont un lien, un
événement ou des objets subordonnés sont conservées. Le module ne détecte pas
leur utilisation dans des scripts.

## 5. Contexte

Le service reçoit le champ **Info** de la variable traduite comme contexte,
p. ex. « Message de l’installation de chauffage ». Claude suit aussi les
instructions qui y figurent, comme « 30 caractères au maximum ». Pour DeepL, le
contexte aide seulement à comprendre le texte.

Un contexte modifié prend effet à la prochaine modification du texte ou avec
**Traduire maintenant**.

## 6. Archive

Chaque traduction est enregistrée dans un objet média masqué sous l’instance. Si
le même texte réapparaît avec le même contexte, il est traduit immédiatement et
sans faire appel au service.

- Changer de service, de modèle, de tutoiement ou vouvoiement ou d’instructions supplémentaires ne modifie pas les traductions archivées. Pour cela, utiliser **Vider l’archive**, puis **Traduire maintenant**.
- Quel que soit le nombre de textes, l’archive est limitée à environ 4 Mo.

### Nombres

Les nombres, les heures et les dates sont des valeurs variables. Une fois
« Pluie à partir de 15:00 avec 28 °C » traduit, « Pluie à partir de 9:30 avec
17 °C » n’a plus besoin du service : le module insère lui-même les nouvelles valeurs.

- 0 et 1 font partie du texte, car d’autres mots en dépendent (« 1 degré », « 2 degrés »). Ils donnent lieu à une entrée distincte.
- Les nombres entiers et décimaux (28 et 27,5) donnent également lieu à des entrées distinctes.
- Les nombres contenus dans des noms (PM10, 3D) et les textes contenant `<`, p. ex. du HTML, restent inchangés.
- Si le service transforme une valeur (15:00 en « 3 PM »), la traduction n’est utilisée que pour ce texte précis.
- Ce procédé ne convient pas aux langues à plusieurs formes de pluriel, p. ex. le polonais ou le russe.

### Lignes

Dans les textes contenant plusieurs messages, placer chacun sur sa propre ligne
(`PHP_EOL`). Seul un nouveau message est alors envoyé au service, quels que
soient l’ordre et la combinaison des autres :

```php
SetValue(12345, implode(PHP_EOL, $Warnings));
```

Les sauts de ligne et les retraits sont conservés. Le JSON ne convient pas comme texte source.

## 7. Fonctionnement et erreurs

- L’ancienne traduction reste en place jusqu’à l’arrivée de la nouvelle, même si le service est en panne.
- Un texte vide vide aussi les traductions.
- En cas d’erreur passagère (pas de connexion, surcharge), une nouvelle tentative a lieu après 15 minutes.
- Si la clé API est refusée, les requêtes sont suspendues jusqu’à ce que la configuration soit appliquée.
- Si l’archive est illisible, elle n’est pas écrasée. L’instance affiche une erreur jusqu’à ce que le fichier soit restauré ou l’archive vidée.
- Les modifications survenues pendant l’arrêt de Symcon sont rattrapées au démarrage.

La variable « Dernière erreur » est vide si tout s’est bien passé. La
consommation (jetons ou caractères) figure dans le journal des messages. Les deux
concernent aussi les requêtes des fonctions de script ; les textes trouvés dans
l’archive n’y apparaissent pas.

## 8. Fonctions de script

Toutes les fonctions renvoient un tableau avec `Status` (0 = OK) et `Message`.

| Fonction | Résultat |
|---|---|
| `TEXTR_TranslateAll($id)` | Traduit toutes les variables immédiatement. `Variables` (écrites), `Requested` (traduites par le service) |
| `TEXTR_TranslateText($id, $Text, $Target, $Context)` | Traduit un seul texte, également avec l’archive. `$Context` peut être vide. `Text` |
| `TEXTR_TranslateTextAll($id, $Text, $Context)` | Traduit un texte dans toutes les langues, avec Claude en une seule requête. `Texts` (code de langue => traduction) |
| `TEXTR_TestConnection($id)` | Vérifie la clé API |
| `TEXTR_GetArchiveInfo($id)` | `Texts`, `Bytes` |
| `TEXTR_ClearArchive($id)` | Vide l’archive |
| `TEXTR_CleanUp($id)` | Supprime les variables de traduction devenues inutiles. `Deleted`, `Kept` |

```php
$r = TEXTR_TranslateTextAll(12345, 'Regen ab 15:00 Uhr', 'Wetterprognose');
echo $r['Texts']['fr'] ?? $r['Message'];
```

Si le service n’a pu traduire qu’une partie des langues, le statut est 4 et les
autres manquent dans `Texts`. Pour ces fonctions, le module ne fait pas de
nouvelle tentative de lui-même.

| Statut | Signification |
|---:|---|
| 0 | OK |
| 1 | Configuration non valide |
| 2 | Une traduction est déjà en cours |
| 3 | Erreur du service de traduction |
| 4 | Traduction partielle, `Message` indique les erreurs |
| 5 | Argument non valide |
| 6 | Archive illisible ou impossible à écrire |

## 9. Confidentialité et coûts

Les textes et le contexte sont envoyés à Anthropic ou à DeepL. **Ne sélectionnez
pas de variables au contenu personnel ou confidentiel.** La conservation et
l’utilisation des données sont soumises aux conditions du service choisi.

Les coûts sont à la charge du titulaire de la clé API. Claude facture des jetons,
DeepL les caractères du texte source par langue cible.

La clé API et l’archive sont enregistrées en clair dans l’installation Symcon et
dans ses sauvegardes.

## 10. Modifications

**1.0 Build 5 :** Les nouvelles langues sont immédiatement proposées comme langue source. Interface et documentation en français et en portugais du Brésil.

**1.0 Build 4 :** Nouvelle fonction `TEXTR_TranslateTextAll`. Les requêtes des fonctions de script figurent dans le journal des messages et dans les variables d’état.

**1.0 Build 3 :** La liste des variables peut être vide.

**1.0 Build 2 :** Nombres traités comme valeurs variables, traduction ligne par ligne.

**1.0 Build 1 :** Première publication.
