# TextTranslator

[English](README.md) · [Deutsch](README.de.md) · [Français](README.fr.md) · [Português (Brasil)](README.pt.md)

O TextTranslator traduz o conteúdo de variáveis do tipo string para vários
idiomas sempre que ele muda. A tradução é feita pelo Claude, da Anthropic, ou
pelo DeepL. Textos já traduzidos vêm de um arquivo de traduções e não geram mais custos.

## Índice

1. [Requisitos](#1-requisitos)
2. [Instalação inicial](#2-instalação-inicial)
3. [Configuração](#3-configuração)
4. [Variáveis de tradução](#4-variáveis-de-tradução)
5. [Contexto](#5-contexto)
6. [Arquivo de traduções](#6-arquivo-de-traduções)
7. [Funcionamento e erros](#7-funcionamento-e-erros)
8. [Funções de script](#8-funções-de-script)
9. [Privacidade e custos](#9-privacidade-e-custos)
10. [Alterações](#10-alterações)

## 1. Requisitos

- IP-Symcon 8.1 ou superior
- Uma chave de API da Anthropic (Claude) ou do DeepL

## 2. Instalação inicial

1. Crie uma instância "TextTranslator".
2. Selecione o serviço e informe a chave de API.
3. Defina os idiomas e o idioma de origem.
4. Adicione à lista as variáveis do tipo string a traduzir e aplique. Sem variáveis, a instância atende apenas às [funções de script](#8-funções-de-script).

Os textos existentes são traduzidos imediatamente.

## 3. Configuração

| Configuração | Significado |
|---|---|
| Serviço de tradução | Claude ou DeepL |
| Claude: Modelo | Opus 5.6 (melhor qualidade), Sonnet 5.6 ou Haiku 5.5 (menor custo) |
| Claude: Instruções adicionais | Valem para todos os textos, p. ex., forma de tratamento e ortografia |
| DeepL: Forma de tratamento | Formal, informal ou padrão do DeepL |
| Idiomas | Todos os idiomas, incluindo o de origem: código, nome e código DeepL. O nome pode indicar uma variante, p. ex., `German (Switzerland)`; ele é enviado ao Claude e se torna o nome da variável de tradução. O código DeepL é necessário quando o DeepL exige uma variante, p. ex., `EN-GB`; vazio significa o próprio código. |
| Idioma de origem | Idioma dos textos originais |
| Variáveis a traduzir | Somente variáveis do tipo string. A lista pode ficar vazia. |
| Uma variável por idioma | Consulte [Variáveis de tradução](#4-variáveis-de-tradução) |
| Traduzir cada linha separadamente | Ativado por padrão. Cada linha tem sua própria entrada, consulte [Arquivo de traduções](#6-arquivo-de-traduções). Desative se houver frases que ocupam várias linhas. |
| Atraso após a última alteração | Tempo de espera. Assim, várias alterações rápidas geram apenas uma solicitação. |
| Número máximo de textos no arquivo | Acima dele, os textos sem uso há mais tempo são removidos |

Botões:

- **Testar conexão** verifica a chave de API.
- **Traduzir agora** processa todas as variáveis, mesmo as que não mudaram.
- **Tamanho do arquivo** mostra o número de textos e o tamanho.
- **Esvaziar arquivo** exclui todas as traduções arquivadas.
- **Limpar** exclui as variáveis de tradução que não correspondem mais à configuração.

## 4. Variáveis de tradução

As traduções ficam **abaixo** da variável traduzida.

- **Uma variável por idioma** (padrão): o ident é o código do idioma. Idents não permitem hífen, por isso `pt-BR` vira `pt_BR`.
- **Uma única variável com JSON:** o ident é `translated` e o conteúdo, p. ex., `{"fr":"Bonjour","pt-BR":"Bom dia"}`.

```php
// Tradução em francês da variável 12345
echo GetValue(IPS_GetObjectIDByIdent('fr', 12345));
```

O nome e a posição das variáveis podem ser alterados, o ident não. O módulo
sobrescreve o conteúdo na próxima tradução.

Se um idioma for removido ou a forma de armazenamento mudar, as variáveis antigas
permanecem até que se clique em **Limpar**. Somente as variáveis criadas por esta
instância são excluídas. As que têm um link, um evento ou objetos subordinados
são mantidas. O módulo não detecta o uso delas em scripts.

## 5. Contexto

O serviço recebe o campo **Info** da variável traduzida como contexto, p. ex.,
"Mensagem do sistema de aquecimento". O Claude também segue instruções contidas
nele, como "no máximo 30 caracteres". Para o DeepL, o contexto apenas ajuda a
entender o texto.

Um contexto alterado passa a valer na próxima alteração do texto ou com
**Traduzir agora**.

## 6. Arquivo de traduções

Cada tradução é salva em um objeto de mídia oculto abaixo da instância. Quando o
mesmo texto reaparece com o mesmo contexto, ele é traduzido imediatamente e sem
usar o serviço.

- Mudar o serviço, o modelo, a forma de tratamento ou as instruções adicionais não altera as traduções arquivadas. Para isso, use **Esvaziar arquivo** e depois **Traduzir agora**.
- Independentemente do número de textos, o arquivo é limitado a cerca de 4 MB.

### Números

Números, horários e datas são valores variáveis. Depois que "Chuva a partir das
15:00 com 28 °C" foi traduzido, "Chuva a partir das 9:30 com 17 °C" não precisa
mais do serviço: o próprio módulo insere os novos valores.

- 0 e 1 fazem parte do texto, porque outras palavras dependem deles ("1 grau", "2 graus"). Eles geram uma entrada própria.
- Números inteiros e decimais (28 e 27,5) também geram entradas separadas.
- Números em nomes (PM10, 3D) e textos com `<`, p. ex., HTML, permanecem inalterados.
- Se o serviço converter um valor (15:00 em "3 PM"), a tradução vale apenas para exatamente esse texto.
- O método não é adequado para idiomas com várias formas de plural, p. ex., polonês ou russo.

### Linhas

Em textos com várias mensagens, coloque cada uma em sua própria linha
(`PHP_EOL`). Assim, somente uma mensagem nova é enviada ao serviço, seja qual for
a ordem e a combinação das demais:

```php
SetValue(12345, implode(PHP_EOL, $Warnings));
```

As quebras de linha e os recuos são mantidos. JSON não é adequado como texto de origem.

## 7. Funcionamento e erros

- A tradução antiga permanece até que a nova esteja disponível, mesmo se o serviço falhar.
- Um texto vazio também esvazia as traduções.
- Em caso de erros temporários (sem conexão, sobrecarga), há uma nova tentativa após 15 minutos.
- Se a chave de API for rejeitada, as solicitações ficam suspensas até que a configuração seja aplicada.
- Se não for possível ler o arquivo, ele não é sobrescrito. A instância mostra um erro até que o arquivo seja restaurado ou esvaziado.
- As alterações feitas enquanto o Symcon não estava em execução são processadas na inicialização.

A variável "Último erro" fica vazia quando tudo deu certo. O consumo (tokens ou
caracteres) aparece no registro de mensagens. Ambos incluem as solicitações das
funções de script; textos encontrados no arquivo não aparecem ali.

## 8. Funções de script

Todas as funções retornam um array com `Status` (0 = OK) e `Message`.

| Função | Resultado |
|---|---|
| `TEXTR_TranslateAll($id)` | Traduz todas as variáveis imediatamente. `Variables` (gravadas), `Requested` (traduzidas pelo serviço) |
| `TEXTR_TranslateText($id, $Text, $Target, $Context)` | Traduz um único texto, também com o arquivo. `$Context` pode ficar vazio. `Text` |
| `TEXTR_TranslateTextAll($id, $Text, $Context)` | Traduz um texto para todos os idiomas, com o Claude em uma única solicitação. `Texts` (código do idioma => tradução) |
| `TEXTR_TestConnection($id)` | Verifica a chave de API |
| `TEXTR_GetArchiveInfo($id)` | `Texts`, `Bytes` |
| `TEXTR_ClearArchive($id)` | Esvazia o arquivo |
| `TEXTR_CleanUp($id)` | Exclui as variáveis de tradução que não são mais necessárias. `Deleted`, `Kept` |

```php
$r = TEXTR_TranslateTextAll(12345, 'Regen ab 15:00 Uhr', 'Wetterprognose');
echo $r['Texts']['fr'] ?? $r['Message'];
```

Se o serviço conseguir traduzir apenas parte dos idiomas, o status é 4 e os
demais faltam em `Texts`. Nessas funções, o módulo não faz uma nova tentativa por
conta própria.

| Status | Significado |
|---:|---|
| 0 | OK |
| 1 | Configuração inválida |
| 2 | Já há uma tradução em andamento |
| 3 | Erro do serviço de tradução |
| 4 | Tradução parcial, `Message` informa os erros |
| 5 | Argumento inválido |
| 6 | Não é possível ler ou gravar o arquivo |

## 9. Privacidade e custos

Os textos e o contexto são enviados à Anthropic ou ao DeepL. **Não selecione
variáveis com conteúdo pessoal ou confidencial.** O armazenamento e o uso dos
dados seguem os termos do serviço escolhido.

Os custos são do titular da chave de API. O Claude cobra por tokens; o DeepL,
pelos caracteres do texto de origem por idioma de destino.

As chaves de API e o arquivo ficam em texto simples na instalação do Symcon e em
seus backups.

## 10. Alterações

**1.0 Build 5:** Novos idiomas podem ser selecionados imediatamente como idioma de origem. Interface e documentação em francês e português do Brasil.

**1.0 Build 4:** Nova função `TEXTR_TranslateTextAll`. As solicitações das funções de script aparecem no registro de mensagens e nas variáveis de status.

**1.0 Build 3:** A lista de variáveis pode ficar vazia.

**1.0 Build 2:** Números como valores variáveis, tradução linha por linha.

**1.0 Build 1:** Primeira publicação.
