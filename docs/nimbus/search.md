# Busca full-text

O pacote `pushinbr/nimbus-search` mantém um índice de busca das entidades do Arcano marcadas com `#[Searchable]` e devolve as entidades que batem com um texto, com filtros e paginação. O motor é o [Meilisearch](https://www.meilisearch.com), pelo SDK oficial em PHP, ou o próprio banco do app, para desenvolvimento e testes.

## Instalação

```bash
pam composer require pushinbr/nimbus-search
```

Precisa de PHP 8.4, do `pushinbr/nimbus` 0.8.21 e do `pushinbr/arcano` 0.2.16 ou mais novos. O service provider é descoberto pelo Composer: registra o observer que sincroniza o índice, os comandos `search:import` e `search:flush` e o gerenciador padrão do `Search::query()`.

## Entidade buscável

```php
use Nimbus\Search\Searchable;

#[Searchable(index: 'products', fields: ['name', 'description'], filterable: ['status'])]
class Product
{
    public ?int $id = null;
    public string $name = '';
    public string $description = '';
    public string $status = 'active';
}
```

- `index`: nome do índice (letras, dígitos, `-` e `_`).
- `fields`: campos da entidade em que o texto é procurado.
- `filterable`: campos que o `where()` aceita.

O documento enviado ao índice tem a chave primária em `id`, os `fields` e os `filterable`. Para montar outro documento, implemente `Nimbus\Search\SearchDocument::toSearchDocument()`.

## Buscar

```php
use Nimbus\Search\Search;

$app->get('/products/search', fn (Request $request) => Search::query(Product::class, $request->query()['q'] ?? '')
    ->where('status', 'active')
    ->paginate(20, $request));
```

- `paginate($porPagina, $request)` devolve um `Nimbus\Pagination\Page`, com `meta` e `links` como o `Paginator` do Nimbus. A página e o `per_page` vêm da query string.
- `get($limite, $offset)` devolve a lista de entidades.
- O motor devolve as chaves primárias, e as entidades vêm do Arcano numa consulta `IN`, na ordem do motor. Uma chave que o índice ainda tem e a tabela não tem mais é pulada.
- `where($campo, $valor)` é igualdade num campo de `filterable`. Outro campo lança `InvalidArgumentException`.

## Sincronização depois do commit

Cada entidade criada, alterada ou apagada chega ao índice só depois do commit, pelo `Database::afterCommit()` do Arcano:

- fora de transação, logo depois da escrita;
- dentro de uma transação, depois do commit externo;
- se a transação for desfeita, nada chega ao índice.

O documento é lido dos valores que acabaram de ser gravados.

Com um `Nimbus\Jobs\JobDispatcher` no container, a escrita confirmada vira o job `Nimbus\Search\Jobs\SyncSearchDocument`, que lê a linha quando roda (e tira o documento se a linha não existir mais). Ponha `SyncSearchDocument::class` na lista do seu `JobCodec`.

## Motores

| `SEARCH_DRIVER` | Uso |
| --- | --- |
| `database` (padrão) | `LIKE ... ESCAPE` (`ILIKE` no PostgreSQL) nos `fields` da tabela da entidade, em ordem de chave primária, com `%` e `_` (e `[` no SQL Server) tratados como texto em todos os bancos. Contagem e paginação ficam no SQL. Sem ranking de relevância: para desenvolvimento e testes. |
| `meilisearch` | Meilisearch em `MEILISEARCH_HOST`, com a chave em `MEILISEARCH_KEY`. |

No Meilisearch:

- Antes da primeira escrita do processo num índice, o driver configura os `searchableAttributes` (os `fields`) e os `filterableAttributes` (os `filterable`).
- O Meilisearch aplica as escritas de forma assíncrona: o documento aparece na busca quando a tarefa termina, em geral em milissegundos.
- A chave vai só no cabeçalho `Authorization` de cada requisição. Nunca entra em log, e o erro de servidor fora do ar cita o host, não a chave. Use uma chave restrita aos índices e às ações do app, e não a master key.
- As requisições saem pelo `Nimbus\Http\Client`: dentro do PAM, uma busca suspende só a Fiber da requisição, e o `Http::fake()` responde nos testes.
- No primeiro deploy, rode o `search:import` de cada entidade buscável: até o índice existir, uma busca com filtro falha com `Index ... not found`.
- Sem fila, o índice é gravado na própria requisição, depois do commit. Com o Meilisearch fora do ar, a linha fica gravada e a requisição falha com o erro do motor. Em produção, registre um `JobDispatcher`, para a atualização virar um job com nova tentativa.
- O Meilisearch conta no máximo `pagination.maxTotalHits` resultados (1000 por padrão), e o `total` e o `last_page` param aí. Aumente esse valor nas configurações do índice para paginar mais fundo.

Para outro motor, registre a sua implementação de `Nimbus\Search\SearchEngine` no container antes do boot.

## Comandos

```bash
pam bin/nimbus search:import 'App\Entity\Product'            # lotes de 500
pam bin/nimbus search:import 'App\Entity\Product' --batch=1000
pam bin/nimbus search:flush 'App\Entity\Product'
```

O `search:import` lê a tabela em ordem de chave primária e limpa o identity map do Arcano a cada lote, então a memória fica estável: 10.000 linhas importam sem crescer. Rode pelo console, não dentro de uma requisição.

## Fora do pacote

- Typesense, Elasticsearch e OpenSearch, facetas, busca geográfica e sinônimos.
