# Operação em produção

## Instalação do runtime

Hosts que usam uma release oficial não instalam PHP, Composer, compilador ou headers.
O artefato contém o binário PAM, a `libphp` privada exata, extensões comuns e uma
árvore INI isolada. O host não precisa ter PHP configurado em `/etc/php`. Para uma
instalação de sistema:

```bash
curl --proto '=https' --proto-redir '=https' --tlsv1.2 \
  --connect-timeout 15 --max-time 60 --max-filesize 1048576 \
  --fail --silent --show-error --location \
  --output pam-install.sh \
  https://github.com/push-in/pam/releases/latest/download/install.sh
sudo env PAM_INSTALL_DIR=/opt/pam PAM_BIN_DIR=/usr/local/bin \
  sh pam-install.sh
rm pam-install.sh
pam doctor
```

Para atualizar, rode `sudo pam self-update`. A partir da 2.2.40, a release nova
vai para o `PAM_INSTALL_DIR` e para o `PAM_BIN_DIR` da instalação em execução,
sem exportá-los de novo. Até a 2.2.39, sem as variáveis o self-update instalava
em `~/.local` e o `pam` da instalação continuava na versão antiga; quem instalou
com prefixo roda o instalador acima uma vez para chegar à 2.2.40. Sem permissão
de escrita nesses diretórios, o self-update falha antes de baixar a release.

O instalador detecta Linux/macOS e x86_64/ARM64, exige exatamente uma entrada
SHA-256 minúscula para o nome exato do pacote, calcula o digest sem entregar o
manifesto à ferramenta de checksum, rejeita caminhos e symlinks inesperados no
arquivo e mantém cada versão em um diretório próprio.
Downloads têm conexão limitada a 15 segundos, duração total limitada a dez
minutos e tetos separados de 1 MiB para metadados, 16 KiB para checksum e 1 GiB
para o runtime compactado. Redirects oficiais permanecem restritos a HTTPS.
Antes da ativação, a extração ignora proprietário/permissões do arquivo e
recusa symlinks, hardlinks, devices, FIFOs, sockets e qualquer entrada que não
seja diretório ou arquivo regular. O conteúdo extraído também fica limitado a
4 GiB e 100.000 entradas; uma violação falha antes da publicação e o trap remove
o diretório temporário. O subprocesso de extração recebe ainda 15 minutos de CPU
e um teto portátil por arquivo de no máximo 4 GiB, limitando o dano antes da
medição pós-extração.
O binário candidato precisa declarar exatamente `pam <versão solicitada>` antes
de um symlink temporário substituir atomicamente o launcher ativo. A sonda fica
limitada a cinco segundos de parede/CPU e poucos KiB em uma única linha; silêncio,
spam, travamento ou diagnóstico extra falham fechados. Falha de
identidade ou interrupção anterior ao rename preserva a versão anterior.
O diretório candidato é primeiro copiado para um staging `.installing` no mesmo
filesystem do destino. Esse diretório também funciona como lock entre processos;
somente após a verificação ele é renomeado atomicamente para a versão final.
Depois da ativação, o instalador mantém a versão atual e as duas versões PAM
anteriores mais recentes da mesma plataforma. Releases reconhecidos mais antigos
são removidos; symlinks e diretórios alheios ao formato PAM não entram na poda.
Tags precisam ser SemVer canônico com prefixo `v`; zeros à esquerda,
identificadores de pré-release vazios ou numéricos com zero à esquerda e build
metadata são recusados igualmente pelo CLI e pelo instalador.
Nos binários oficiais, `pam self-update` fixa em compilação a identidade pública
da chave de evidência. Antes de iniciar o instalador embutido, verifica a
assinatura Ed25519 canônica do manifesto compacto do alvo, os códigos inteiros de
Runtime/plataforma/arquitetura e o digest autorizado do pacote. O instalador só
prossegue quando manifesto assinado, checksum estrito e bytes baixados concordam.
Builds locais sem `PAM_UPDATE_SIGNING_IDENTITY_SHA256` recusam self-update.
Um release-ponte pode fixar também uma única identidade sucessora distinta por
`PAM_UPDATE_NEXT_SIGNING_IDENTITY_SHA256`. A chave nova precisa ser anunciada por
canal independente antes desse release; o updater nunca aprende uma raiz nova da
rede. Perda da chave sem release-ponte exige reinstalação verificada.
A cópia temporária do instalador nasce diretamente em modo `0700` e possui uma
guarda transacional: falha ao escrever, sincronizar, proteger, iniciar ou concluir
não deixa scripts parciais silenciosos em `/tmp`; erro de remoção é reportado.
Um manifesto histórico válido também não pode provocar rollback silencioso: o
binário compara SemVer antes de baixar o manifesto e rejeita versões anteriores.
Downgrade de recuperação exige versão explícita e `--allow-downgrade`; a opção é
inválida com `--check` ou seleção automática de latest.
Sem versão na linha de comando, `pam self-update` e `--check` descobrem a última
release pela API do GitHub (`PAM_RELEASE_API_URL`). Com `GH_TOKEN` ou
`GITHUB_TOKEN` no ambiente (nessa ordem, como o `gh`; variável vazia conta como
ausente), o token vai no header `Authorization`, mas só quando a API é
`https://api.github.com`: um CI que exporta o token do GitHub e aponta
`PAM_RELEASE_API_URL` para um espelho não o entrega ao espelho. Para um espelho
que pede autenticação, use `PAM_RELEASE_API_TOKEN`, que vai para a API
configurada, seja qual for o host. O token segue por um arquivo `0600` passado
ao curl, nunca no argv, e não aparece em saída nem erro. Sem token, a API do
GitHub aceita 60 consultas por hora por IP. Se a API falha
ou responde 403/429, o CLI lê o redirect de `https://github.com/push-in/pam/releases/latest`
(`PAM_RELEASE_LATEST_URL`) para `/releases/tag/vX.Y.Z`, sem segui-lo. A tag
descoberta é só candidata: a release ainda passa pelo manifesto assinado. Se os
dois caminhos falham, o erro é `PAM-E009`, e o Fix diz se foi limite de taxa,
sugere o token e o comando com versão explícita, `pam self-update vX.Y.Z`.
`pam self-update --check` também verifica o manifesto assinado completo do alvo
antes de anunciar uma versão mais nova; ausência do asset, chave incorreta,
assinatura inválida, alvo divergente ou pacote acima do limite tornam o check uma
falha, não uma recomendação otimista.
O `pam self-update` ativa a versão nova para o próximo comando, não para processos
que já rodam: o `pamd` e os apps do `pam up` continuam no binário com que
subiram, mesmo depois de `pam restart <app>`. Para levá-los à versão nova, rode
`pam daemon stop` (os apps seguem servindo) e, com o CLI novo, `pam restart <app>`
para cada app do `pam ps`. Unit de boot gravado pela 2.2.30 ou anterior aponta
para o diretório versionado da release que o gravou, que o instalador apaga duas
atualizações depois; rode `pam startup --install` uma vez para que ele passe a usar
o link `pam` ativo. Desde a 2.2.31, o próprio `pam self-update` imprime esses passos
quando encontra um `pamd` ou um unit numa release anterior
([process-manager.md](process-manager.md#updating-pam-under-managed-applications)).
O launcher define o caminho privado da `libphp` (`LD_LIBRARY_PATH` ou
`DYLD_LIBRARY_PATH`), `PHPRC`, `PHP_INI_SCAN_DIR` e o diretório de extensões antes
de iniciar o runtime. No macOS, o mesmo artefato inclui os XCFrameworks
verificados necessários para gerar aplicativos iOS. Somente quem compila o PAM a
partir do código-fonte precisa do SDK PHP Embed.

## Inicialização

```bash
pam composer install --no-dev --classmap-authoritative
pam doctor
pam start index.php \
  --workers 8 \
  --max-requests 10000000 \
  --graceful-timeout 15000 \
  --startup-timeout 30000 \
  --watchdog-grace 250 \
  --restart-backoff 100 \
  --admin-address 127.0.0.1:3010
```

Num projeto PAM Native, rode também `pam production certify` antes do build: é a
certificação de produção do pacote `pushinbr/pam-native`. Um app de servidor não
tem esse comando, e ele responde `PAM-E005`.

Para Laravel, o entrypoint gerado é `pam.php`:

```bash
pam composer install --no-dev --classmap-authoritative
APP_ENV=production APP_DEBUG=false pam start pam.php \
  --workers 8 \
  --max-requests 1000000 \
  --admin-address 127.0.0.1:3010
```

O host `Pam\Laravel` está no binário; o projeto mantém somente o Laravel e suas
dependências normais no `vendor`. Faça cache de configuração/rotas apenas quando
o deploy realmente não depender de configuração dinâmica e aqueça os workers
antes de liberar tráfego.

O Laravel executa uma requisição/callback Socket por worker porque managers e
facades possuem estado process-global. `Pam\Laravel` fixa
`maxConcurrentRequests=1` e recusa override inseguro; aumente `--workers` para
concorrência. Uma requisição que chega a um worker ocupado espera o slot (até
`requestTimeoutMs`) em vez de receber `503`.

### Prefork e balanceamento de conexões (Linux)

Com `--workers` maior que 1 no Linux, o master inicia um processo zygote por
geração. O zygote inicializa o Zend Engine e o OPcache/JIT uma única vez e faz
`fork` de cada worker antes de qualquer código PHP rodar. Assim todos os workers
da geração compartilham o mesmo segmento de OPcache/JIT, como os filhos do
PHP-FPM, em vez de manter uma cópia por processo disputando cache L3 e RAM.
Composer, runtime e aplicação continuam inicializando em cada worker, com estado
PHP limpo. Um `SIGHUP` cria um zygote novo, então a nova geração enxerga o código
atualizado mesmo com `opcache.validate_timestamps=0`.

Os workers de um mesmo zygote também balanceiam conexões HTTP (sem TLS) pelo
menor número de conexões: quando um worker aceita uma conexão com 2 ou mais
conexões acima do irmão menos carregado, ele repassa o socket para esse irmão
(`SCM_RIGHTS`, uma vez por conexão, nunca por requisição). Isso corrige o
desequilíbrio do hash do `SO_REUSEPORT` com clientes keep-alive, que é o que
define o p99. As conexões que viraram WebSocket contam nesse número (um worker
com milhares de clientes WebSocket não está ocioso), mas não contam no
`maxConnections` nem seguram o dreno: o WebSocket tem o limite próprio
(`websocketMaxConnections`). Um worker nunca recebe uma conexão repassada
além do próprio `maxConnections`: cada um publica quantas ainda aceita, e o
repasse reserva uma dessas vagas antes de o socket sair; um repasse que não
chega (o receptor estava no limite de descritores, `EMFILE`) devolve a vaga. O
canal de repasse é um socket Unix abstrato (sem arquivo), que qualquer processo
do mesmo network namespace alcança: o worker só aceita dele um descritor cujo
remetente (`SO_PASSCRED`) tem o mesmo uid e é um worker irmão.

- `PAM_PREFORK=0` volta a iniciar cada worker com `exec`, cada um com o próprio
  OPcache.
- `PAM_BALANCE=0` desliga só o balanceamento de conexões.
- Em `ps`, o zygote aparece com a mesma linha de comando do master (`pam start …`;
  no Linux x86_64, com o nome de processo `pam-engine`), e os workers como filhos dele.
- Se o zygote morrer, os workers da geração morrem junto e o master os recria com
  `exec`, sem compartilhar OPcache, até o próximo reload.
- Conexões TLS terminadas pelo próprio Pam ainda não são balanceadas.

### Zygote pós-boot (`PAM_PREFORK_BOOT=app`)

No modo pós-boot o zygote vai além do engine: ele inicializa Composer, o runtime
e a aplicação uma vez (para o Laravel Octane: cria a aplicação, roda os
bootstrappers, carrega config, rotas e providers, exatamente o que o worker do
Octane faz antes da primeira requisição) e faz `fork` dos workers a partir desse
estado quente. Um worker fica pronto em poucos milissegundos e todas as páginas
tocadas no boot ficam compartilhadas por copy-on-write.

- O modo pós-boot é o padrão de todo script desde a 2.2.29. Um boot que deixou
  conexões ou pipes abertos é a exceção: nesse caso o Pam volta sozinho ao fork
  pré-boot (veja abaixo). `PAM_PREFORK_BOOT=app` força o pós-boot mesmo assim;
  `PAM_PREFORK_BOOT=engine` volta ao fork pré-boot, como na 2.2.28.
- Um `SIGHUP` (`pam octane:reload`) cria um zygote novo, que inicializa a
  aplicação a partir do código atual antes de forkar a nova geração; a geração
  anterior continua atendendo até a nova ficar pronta.
- Recycling por `--max-requests` e workers que caem são forkados de novo do
  mesmo zygote, sem reinicializar a aplicação.

O cluster de um comando só (`PAM_WORKERS=N pam script.php`) também forka a aplicação
já inicializada e segue as mesmas regras de conexões, arquivos e hooks `Pam\Fork`. A
desconexão acontece logo depois do script, antes de os módulos do servidor abrirem os
próprios sockets (por exemplo o das tabelas compartilhadas).

A linha `pam: serving <url>` de `pam script.php` só sai quando o Pam já escuta: com um
processo, depois de abrir o listener; no cluster, quando o primeiro worker fica pronto
(no macOS, quando o listener compartilhado abre). Quem espera essa linha num wrapper ou
num script de deploy pode tratá-la como "pronto". Uma porta ocupada sai com `PAM-E008`
(código 70) e sem essa linha, como na 2.2.28:

```text
× ERROR [PAM-E008] cannot listen on 127.0.0.1:8080: Address already in use (os error 98)
```

No cluster, o `PAM-E008` sai quando todos os workers falham ao escutar. Um worker que
sai antes de ficar pronto por outro motivo (um hook `afterFork` que lança, por exemplo)
para o cluster com `PAM-E004`, em vez de ser forkado de novo sem fim.

Ocupada quer dizer que qualquer socket já escuta na porta: outro programa ou outro Pam,
inclusive uma segunda instância do mesmo app (um deploy que sobe a versão nova antes de
parar a antiga, uma unit duplicada). Os workers de um Pam dividem a porta com
`SO_REUSEPORT`, mas, antes do primeiro listener, o Pam confere a porta com um `bind` sem
`SO_REUSEPORT`, e um `pam script.php` com um processo só nem liga a opção. Assim, a
segunda instância sai com `PAM-E008` em vez de dividir as conexões com a primeira (da
2.2.29 até a 2.2.33 ela subia e as duas atendiam). Vale para `pam script.php`,
`PAM_WORKERS=N` e `pam start`, que antes dava `PAM-E004` para a porta ocupada. Pare a
instância antiga antes, ou veja quem escuta a porta com `ss -ltnp 'sport = :8080'`.

Duas instâncias disparadas no mesmo instante (duas units no boot, um deploy que roda
duas vezes) também não dividem a porta: antes do `bind` de conferência, o Pam pega um
lock do endereço, e a que não consegue sai com `PAM-E008`. O lock vale para o mesmo
usuário, o único que o kernel deixa entrar no grupo do `SO_REUSEPORT`, e some com o
processo, mesmo num `kill -9`. Uma instância sem `PAM_WORKERS` pega o mesmo lock antes do
`bind` (sem ele, os dois `listen()` podiam falhar juntos e nenhuma servir) e o solta com o
listener quando começa o drain (o `SIGTERM` é atendido assim que o handler PHP em curso
volta), então uma instância nova sobe enquanto a antiga fecha as conexões que ainda tem. No Linux é um socket Unix abstrato
(`@pam/listen/<uid>/<host>:<porta>`, visível em `ss -xlp`), por namespace de rede como
o próprio `SO_REUSEPORT`; no macOS, um `flock` num arquivo do diretório temporário do
usuário.

O Pam trata de forma genérica o que não pode atravessar o `fork`:

- **Conexões e pipes abertos no boot:** depois dos hooks `beforeFork`, o Pam
  procura os sockets conectados (MySQL, Redis, um broker, um socket cru), os
  pipes (um processo auxiliar aberto com `proc_open`) e os pseudo-terminais
  (`proc_open` com `pty`) que o boot deixou abertos.
  - **No padrão,** se achar algum, cada worker faz o próprio boot, como na
    2.2.28. A maioria dos clientes (PDO, streams) não reconecta sozinha, e um
    pipe dividido entre workers entrega a uma requisição a resposta de outra. O
    log diz qual fd achou:
    `pam: post-boot zygote disabled (the application left 1 connection open after boot (fd 9: connection to 127.0.0.1:3306); ...)`.
    Para continuar no pós-boot, abra a conexão no primeiro uso (ou feche-a num
    `beforeFork`), ou reabra-a num `afterFork` e defina `PAM_PREFORK_BOOT=app`.
  - **Com `PAM_PREFORK_BOOT=app`, no cluster do `PAM_WORKERS` e no padrão sem
    nada aberto,** o Pam faz o fork a partir da aplicação e trata cada
    descritor uma vez, antes do primeiro fork:
    - todo socket, inclusive listeners e sockets sem conexão, vira um socket
      novo e desconectado. O objeto PHP dono dele recebe "not connected" no
      primeiro uso e precisa reconectar;
    - o pipe ou pseudo-terminal aberto no boot vira uma ponta cujo outro lado
      já está fechado: ler dá EOF, escrever dá EPIPE, e nenhum worker lê o dado
      de outro. Um auxiliar que termina quando o stdin fecha termina no fork:
      abra-o num `afterFork`, um por worker.

    Cada um gera uma linha de log
    (`pam: closed a connection to 127.0.0.1:3306 left open after boot (fd 9) before forking the workers; ...`).
  - **Ficam como estão:** cópias de stdin, stdout e stderr (um `php://stderr`
    aberto no boot), que todos os processos dividem de propósito, e os pipes
    e sockets que o processo já tinha antes do boot (passados pelo
    supervisor). Se o boot fecha um desses e abre outro que pega o mesmo
    número de fd, o novo é do boot. No macOS, onde o `fstat()` não dá inode a
    socket TCP ou UDP, o Pam reconhece o socket herdado pela família, pelo tipo
    e pelos endereços local e remoto.
- **Arquivos:** cada worker reabre os arquivos regulares herdados
  (`/proc/self/fd/N`) e ganha offset e `flock` próprios. A saída do processo
  fica de fora: as constantes `STDOUT`/`STDERR` e um `php://stdout` ou
  `php://stderr` aberto no boot são cópias dos fds 1 e 2 e continuam dividindo
  o offset com eles, então `pam start app.php > app.log 2>&1` não perde linhas
  (desde a 2.2.30; na 2.2.29 use `>>`, journald ou `StandardOutput=append:`).
  Um log que a própria aplicação abre no boot deve usar modo de anexar (`'a'`,
  como o Monolog e o Laravel já fazem): sem `O_APPEND`, cada worker escreve do
  próprio offset, por cima das linhas dos outros.
- **Aleatoriedade:** as sementes de `mt_rand`/`rand`/`shuffle`/`str_shuffle`/
  `array_rand`, `lcg_value` e `uniqid` são reiniciadas em cada worker;
  `random_bytes`/`random_int` usam o CSPRNG do kernel.
- **PIDs, identidade e timers:** `PAM_WORKER_ID` e o resto do ambiente do
  worker são aplicados antes dos hooks `afterFork`; `max_execution_time` é
  rearmado; a identidade de nó dos sockets do Pam usa o PID do worker.
- **OPcache/JIT:** continuam no segmento compartilhado da geração, como no modo
  pré-boot e no PHP-FPM.
- **OOM killer:** cada worker forkado soma 300 ao próprio `oom_score_adj`, então
  sob falta de memória o kernel mata o worker que está crescendo, e não o
  zygote (o maior processo ocioso no modo pós-boot), cuja morte derrubaria
  todos os workers da geração de uma vez.

Hooks para o framework resetar o resto:

```php
\Pam\Fork::beforeFork(fn () => $broker->disconnect()); // uma vez, no zygote
\Pam\Fork::afterFork(fn () => $metrics->setWorker(getenv('PAM_WORKER_ID')));
pam_before_fork($callback); pam_on_fork($callback);    // atalhos globais
\Pam\Fork::isForkedWorker();                          // true num worker forkado
```

O `pushinbr/pam-octane` registra o `beforeFork` que fecha as conexões de banco
(`DB::disconnect`) e Redis (`Redis::purge`) das duas aplicações que o comando
`pam:octane` mantém (a do console e a do worker do Octane).

O Pam volta sozinho ao fork pré-boot, com uma linha
`pam: post-boot zygote disabled (<motivo>); falling back to pre-boot forking`,
quando o script não inicia um servidor HTTP, quando um hook `beforeFork` lança exceção,
quando o processo tem mais de uma thread depois do boot, quando o boot deixou
conexões ou pipes abertos sem `PAM_PREFORK_BOOT=app` e quando há pools de
runtime (`--pool`), que inicializam um runtime por pool.

Um boot que lança exceção, tem erro fatal ou sai com status diferente de zero
é erro da aplicação, e não motivo de fallback: o erro aparece uma vez, e o
`pam start` para com o código 70 (`PAM-E004 ... the application failed while
booting`), sem bootar a aplicação de novo em cada worker. Num `SIGHUP`, a
geração em uso continua atendendo. Uma aplicação que só consegue bootar dentro
de um worker (que depende de `PAM_WORKER_ID` no boot, por exemplo) usa
`PAM_PREFORK_BOOT=engine`.

Medido (build release, Laravel 12 + Octane, MySQL 8.4 e Redis 7 em containers,
Intel Core Ultra 9 185H):

| | pós-boot, 8 workers | pré-boot, 8 workers | pós-boot, 16 workers | pré-boot, 16 workers |
|---|---:|---:|---:|---:|
| PSS total (workers + zygote) | 158 MB | 225 MB | 199 MB | 317 MB |
| PSS por worker | 15,2 MB | 25,5 MB | 10,4 MB | 18,6 MB |
| spawn → pronto (p50) | 4 ms | 31 ms | 2 ms | 452 ms |
| reload (`SIGHUP` → geração pronta) | 342–524 ms | 423–564 ms | 363–504 ms | 524–646 ms |

Garantias de segurança e robustez:

- O diretório de runtime do master é criado de forma atômica com modo 0700
  (`mkdir` com o modo final, sem `chmod` depois) e nome com 128 bits aleatórios em
  `$TMPDIR`. O Pam nunca reaproveita uma entrada existente e recusa um diretório
  que seja symlink, de outro usuário ou acessível por grupo/outros.
- Sinais para workers forkados (`SIGTERM` de drenagem, `SIGKILL` do watchdog) são
  entregues pelo zygote, que é o pai do worker e só sinaliza PIDs que ainda não
  reapou. O master nunca chama `kill()` num PID que pode ter sido reciclado.
- O zygote confere em `/proc/self/status` que tem uma única thread antes de cada
  `fork()` e recusa o fork caso contrário.
- Um descritor recebido de um irmão só é servido se for um socket TCP
  (`SO_PROTOCOL`) IPv4/IPv6 do tipo stream e conectado, nunca um socket em escuta
  (`SO_ACCEPTCONN`). Um descritor recusado libera na hora a contagem que o
  remetente reservou; os contadores nunca ficam abaixo de zero.
- Ao drenar, o worker remove o nome do seu socket de repasse antes de esvaziar a
  fila: um irmão que ainda o escolha recebe erro no `sendmsg` e atende a conexão
  ele mesmo. O que já estava na fila é atendido (uma requisição, depois
  `Connection: close`) em vez de ser fechado com reset.

Use `SIGTERM` para shutdown e `SIGHUP` para trocar a geração:

```bash
kill -HUP <pid-do-master>
kill -TERM <pid-do-master>
```

Workers devem ser tratados como descartáveis. `--max-requests` limita o impacto de
fragmentação ou crescimento de caches de bibliotecas de terceiros. O padrão é 10
milhões e o master escalona o limite para baixo em até 25% entre workers (cada um
recebe entre 75% e 100% do valor) para evitar que eles reciclem juntos. O limite
marca quando o worker pede o substituto, não quantas requisições ele atende: ele
continua atendendo enquanto o substituto inicializa (no máximo
`--startup-timeout`) e só drena quando o substituto já conta como Ready no
`/ready`, então as requisições além do limite são as que chegam durante essa
inicialização, e o `/ready` não oscila na troca. Um corte estrito deixaria o slot vazio
nesse intervalo e, com um único worker, recusaria conexões. Calibre o valor
final a partir do RSS observado no soak test.

### Task workers e tabelas compartilhadas

`--task-workers N` (ou `auto`, um por CPU) inicia, além dos workers HTTP, N
workers que não recebem tráfego público: eles executam tarefas
(`Octane::concurrently()`, dispatch de tasks) e recebem um tick por segundo
(`Octane::tick()`, intervalos do cache `octane`). Escutam apenas num endereço de
loopback privado, autenticado por um token aleatório por servidor, e são
reciclados, recarregados e reiniciados como os workers HTTP. O master segura a
porta desse endereço, e a de cada `--pool`, do boot até o fim do servidor, inclusive
enquanto o único worker do endereço espera o restart: outro usuário da máquina não
consegue ocupá-la para receber o token e as tarefas. Uma nova tarefa vai
primeiro para um task worker ocioso. O padrão é 0: sem a opção não existe
processo, timer nem conexão extra.

Tabelas compartilhadas (`Pam\Shared\Table`, as tabelas e o cache do Octane)
ficam em segmentos `memfd` que o master entrega aos workers via `SCM_RIGHTS`,
criados na primeira vez que um worker abre a tabela. O conteúdo sobrevive a
`--max-requests`, `SIGHUP` e workers mortos, e o kernel libera tudo quando o
master termina, inclusive após `SIGKILL`. Páginas só são consumidas conforme
linhas são escritas. `PAM_SHARED_MEMORY_MAX_BYTES` limita o total reservado
(padrão: metade da RAM).

Um worker morto no meio de uma escrita (`kill -9`, OOM) nunca deixa uma linha
corrompida visível: o próximo worker que precisa daquele trecho da tabela assume
o lock do processo morto, descarta a escrita interrompida (como uma entrada
expulsa do cache) e recupera as linhas perdidas quando a tabela enche.

### Deploy por symlink

`pam start current/index.php` guarda o caminho sem resolver o symlink. Cada
geração de workers resolve `current` de novo, então trocar o symlink de forma
atômica (`ln -s releases/N current.next && mv -T current.next current`) e enviar
`SIGHUP` ao master sobe a nova release sem downtime.

### Reciclagem sem perda (make-before-break)

`--max-requests` e `SIGHUP` nunca reduzem a capacidade nem derrubam requisições:

1. Um worker que atinge `--max-requests` pede ao master um substituto e continua
   atendendo. O master inicia e aquece o substituto (fork do mesmo zygote) e só
   depois que ele está pronto manda `SIGTERM` ao antigo. No reload, a geração
   nova inteira fica pronta antes da antiga começar a drenar.
2. O worker que drena sai do balanceamento (irmãos param de repassar conexões a
   ele) e toda resposta HTTP/1 passa a levar `Connection: close`: cada conexão
   termina a requisição em andamento, ou a próxima que chegar, e fecha limpa; o
   cliente reconecta e cai num worker ativo. Conexões que ficam ociosas por
   `PAM_DRAIN_IDLE_MS` (padrão 1000) e conexões HTTP/2 recebem o shutdown
   gracioso (`GOAWAY`). Uma conexão aceita um instante antes do drain, com a
   primeira requisição ainda no buffer, é atendida em vez de fechada.
3. O listener continua aceitando por `PAM_DRAIN_QUIESCE_MS` (padrão 100),
   repassando conexões a irmãos ativos, e então o worker solta a sua cópia; o
   socket segue aberto no master e no substituto (sem master, o worker esvazia
   a fila do kernel antes de fechar).
   O accept roda no loop do worker, a mesma thread do PHP.
4. O master espera a drenagem até `--graceful-timeout` e então mata o processo.

Os listeners pertencem ao master. Cada worker de um cluster registra o seu
listener `SO_REUSEPORT` no master (um socket no diretório de runtime privado), e a
próxima encarnação do mesmo worker (substituto por `--max-requests`, reinício
após crash ou o mesmo id na próxima geração) adota esse socket em vez de abrir
outro. Um listener com conexões na fila nunca é fechado durante um recycle ou
reload: o worker antigo para de aceitar e o novo aceita da mesma fila. Por isso
não há reset de handshake, com ou sem `net.ipv4.tcp_migrate_req`. O master só
fecha um listener quando nenhuma geração usa mais aquele endereço, quando o
worker cai e vai esperar backoff antes de reiniciar, e no shutdown.

### Threads e pilhas por worker

- Cada worker serve HTTP e roda o PHP na mesma thread: uma chamada bloqueante
  segura as outras conexões do worker até voltar ou até o prazo da requisição
  (veja o [modo inline](security-checklist.md#modo-inline)). `PAM_IO_THREADS`
  não tem efeito desde a 2.2.29; de 2.2.25 a 2.2.28 trazia threads de I/O
  separadas.
- TLS roda na thread do worker, a não ser que o worker tenha 3 ou mais CPUs
  (CPUs disponíveis divididas pelos workers): aí 2 threads auxiliares fazem o
  handshake e a criptografia, e o worker recebe a conexão já em texto claro.
  `PAM_TLS_THREADS=N` (0 a 16) fixa o número, e `PAM_TLS_OFFLOAD=handshake`
  deixa com as threads só o handshake ([TLS](#tls-em-threads-auxiliares)).
- Toda requisição roda numa Fiber. No Linux o Pam guarda até
  `PAM_FIBER_STACK_POOL_CAPACITY` (padrão 8) pilhas C de Fiber liberadas e as
  devolve à próxima Fiber do mesmo tamanho, já com guard page: sem `mmap`,
  `mprotect`, `madvise`, `prctl`, `munmap` nem page faults por requisição. Só a
  memória da pilha é reaproveitada (nenhum objeto Fiber ou estado PHP), e só
  volta ao pool uma pilha cuja guard page o kernel aplicou.
  `PAM_FIBER_STACK_POOL=0` desliga; `PAM_FIBER_STACK_POOL_SCRUB=1` zera e libera
  as páginas de cada pilha devolvida (menos RSS, um syscall e page faults a mais
  por Fiber). Detalhes em `native/fiber_stack_pool.c`.
- `DateTime::format()`/`DateTimeImmutable::format()` com `DATE_ATOM` (ou
  `DATE_RFC3339`) de horários em UTC ou em offset fixo são escritos em C, com os
  mesmos bytes do PHP; outros formatos e fusos seguem para o PHP.
  `PAM_FAST_DATE_FORMAT=0` desliga.
- `pam_native_utc_datetime($valor, $prototipo)` devolve o mesmo
  `DateTimeImmutable` que `new DateTimeImmutable($valor, UTC)` para um timestamp
  de banco `AAAA-MM-DD HH:MM:SS` (clone do protótipo com data, hora e epoch
  preenchidos), ou `null` para qualquer outra entrada. O Arcano usa quando a
  função existe.

### Timeout de requisição

`requestTimeoutMs` é um limite rígido. Uma requisição que o excede recebe
`504 Gateway Timeout` com `Connection: close`, mesmo quando o handler bloqueia a
thread do PHP (`sleep()`, loop, chamada bloqueante): o transporte responde por
conta própria, e o worker passa a drenar. Uma requisição suspensa numa Fiber
recebe o `504` no próprio prazo.

Código PHP que segura a thread depois do prazo (um laço em CPU, um laço de
retry em volta de `usleep()`, um laço que o JIT do opcache compilou) é parado
na próxima checagem de interrupção da VM (volta de laço, chamada de função,
retorno de uma função interna):
- **Primeiro, uma exceção.** O código recebe `Pam\Http\RequestTimedOut`, um
  `\Error`: um `catch (\Exception)` não a pega, e os `finally` e as limpezas da
  requisição rodam (o estado por requisição do framework, o rollback de uma
  transação). O framework, ou o runtime num handler sem framework, registra a
  exceção no log com o arquivo e a linha de onde o código estava.
- **Depois, o erro fatal.** Se o código engole a exceção (um
  `catch (\Throwable)` dentro do laço) e segura a thread mais um segundo, ele
  recebe o erro fatal do `max_execution_time`
  (`Maximum execution time of N ms exceeded (requestTimeoutMs)`). Aí os
  `finally` não rodam, e o worker não roda mais PHP.
- O cliente recebe `504` nos dois casos, no HTTP/2 e no HTTP/3 também, seja
  qual for a página que o framework montou a partir da exceção.
- **Depois disso, o worker não roda mais PHP**, como depois de um `exit` ou de
  um erro fatal. A exceção pode ter cortado uma limpeza no meio (um `finally`
  que ainda não tinha limpado o usuário logado, um rollback depois de I/O
  lento), mesmo quando a aplicação a pegou e respondeu, e nada diz o que ficou
  para trás. As requisições que o worker já segura, inclusive a próxima de uma
  conexão keep-alive que chegou durante o bloqueio, recebem `503` com
  `Retry-After: 1` (`worker is restarting after a request timeout`), o worker
  drena e é trocado, e o cliente repete no substituto.

Uma chamada nativa longa (um `sleep()` único, I/O bloqueante, uma extensão em
C) não passa por essa checagem: ela termina com o `SIGTERM` abaixo, e a exceção
vem quando ela volta.

Com `pam start`, um worker que não volta do PHP até o prazo mais
`--watchdog-grace` é trocado make-before-break, como no `--max-requests`:
- o master sobe um substituto, que assume o listener do worker com as conexões
  que esperam nele. As requisições que chegaram durante o bloqueio são atendidas
  pelo substituto, sem reset;
- com o substituto pronto, o worker preso recebe `SIGTERM`, que interrompe um
  `sleep()` em andamento. Quando o PHP volta, ele atende o que já tinha aceitado
  e sai;
- se ele não sair em `--graceful-timeout` (padrão 15 s), o master o mata com
  `SIGKILL`. Sem substituto pronto nesse prazo (um boot que falha), o master
  mata o worker preso e o reinicia como numa queda.
- cada slot mantém no máximo um worker preso drenando. Se o substituto também
  trava antes de o anterior sair, o anterior morre na hora com `SIGKILL`: um
  cliente que manda uma requisição presa a cada prazo não empilha processos.

### Uploads

Como os SAPIs do PHP, o Pam grava cada arquivo de um `multipart/form-data` em um
arquivo temporário (`upload_tmp_dir`, ou o diretório temporário do sistema,
modo 0600) enquanto lê o corpo; nada é mantido em memória além de um buffer de
1 MiB por arquivo em escrita. Valem os limites do PHP: `upload_max_filesize`
(`UPLOAD_ERR_INI_SIZE`), o campo `MAX_FILE_SIZE` (`UPLOAD_ERR_FORM_SIZE`),
`max_file_uploads` e `post_max_size` (corpo acima dele chega com `$_POST` e
`$_FILES` vazios, como no PHP-FPM; o Laravel responde `413`). Também valem
`max_multipart_body_parts` e `max_input_nesting_level`: como no PHP, um campo de
arquivo cujo nome aninha mais níveis que o limite (contando o nível da
propriedade em `$_FILES`, então `a` seguido de 63 `[]` é o máximo com o padrão
64) é descartado, junto com o que o mesmo nome base já tinha. Também como no
PHP, um arquivo cujo nome tem colchetes que não fecham, ou algo além de `[`
depois de um `]` (`a[b`, `a[b]c[d]`, `a[[b]]`), é ignorado sem ser gravado, e
com ele todos os arquivos seguintes do corpo; os campos de texto não mudam. Um
nome que começa com `[` (`[a]`) não entra em `$_FILES`, mas, como o descartado
por aninhamento, conta em `max_file_uploads`. Como em `$_POST`, o nome base do
campo de arquivo perde os espaços do começo e troca `.` e espaço por `_`
(`user.avatar` fica em `$_FILES['user_avatar']`). Um campo de arquivo deixado
vazio (`filename=""`) entra com `UPLOAD_ERR_NO_FILE` e `type` vazio, sem contar
em `max_file_uploads`. O `type` de cada arquivo é o `Content-Type` da parte
até o primeiro `;` (`text/plain; charset=utf-8` fica `text/plain`), como no
PHP. O campo `MAX_FILE_SIZE` vale para os arquivos enviados depois dele e é lido
como no PHP: o nome em qualquer caixa e só os dígitos do começo (`2x` é 2). Os
mesmos limites valem para multipart num `PUT`, num `PATCH` ou em HTTP/2. `php://input` fica
vazio para multipart. Os arquivos são registrados para `is_uploaded_file()` e
`move_uploaded_file()` e apagados ao fim da requisição se a aplicação não os
moveu. Um upload de 1 GB funciona com o `memory_limit` padrão de 128M, desde que
`upload_max_filesize` e `post_max_size` (padrão 2M e 8M) estejam acima do
tamanho: defina os dois num `.ini` de um diretório em `PAM_PHP_INI_SCAN_DIR`.
`maxBodyBytes` limita só corpos mantidos em memória (JSON, formulários
urlencoded, corpos crus) e não se aplica a multipart.

## Proxy e TLS

Pam pode terminar TLS/HTTP2 e QUIC/HTTP3 diretamente, mas um proxy dedicado
continua útil para certificados automatizados, WAF e roteamento. HTTP/3 exige que
TCP e UDP estejam liberados na porta configurada; mantenha `http3 => false` quando
o ambiente não expuser UDP. Toda resposta TCP com TLS anuncia o HTTP/3 com
`alt-svc: h3=":PORTA"; ma=86400`. Respostas HTTP/3 trazem `content-length` (quando o
tamanho é conhecido) e `date`, como HTTP/1.1 e HTTP/2 (RFC 9110/9114); cookies repetidos
chegam ao PHP unidos por `; ` e `:authority` vira o header `Host` (RFC 9114 §4.2.1).
Configure `trustedProxies` somente com endereços ou faixas CIDR
realmente confiáveis (`['10.0.0.0/8', '172.16.0.1']`), ou pela variável `PAM_TRUSTED_PROXIES`
(separada por vírgula, somada à opção). Headers encaminhados por peers não confiáveis são
ignorados. Com o peer confiável, o cliente é a entrada de `X-Forwarded-For` mais à direita que não
é um proxy confiável: o que estiver à esquerda foi escrito pelo próprio cliente. Entradas que não
são IP param a busca no último proxy confiável. `*` confia em qualquer peer e gera um aviso no boot.

Certificado e chave são relidos somente quando um novo worker inicia. Após renovar
arquivos, envie SIGHUP ao master.

O handshake e a criptografia TLS rodam em threads auxiliares de cada worker
quando sobram CPUs para ele (2 threads com 3 ou mais CPUs por worker; com
menos, o TLS fica na thread do worker). `PAM_TLS_THREADS=N` (0 a 16)
fixa o número; `0` mantém o TLS na thread do worker. As chaves de session
ticket são as mesmas em todos os workers, então a retomada de sessão funciona
entre eles.

### TLS em threads auxiliares

A configuração mais rápida para TLS é um worker por CPU, que é o padrão do
`pam start`: cada worker faz o próprio TLS, sem threads auxiliares, e gasta
menos CPU por requisição que qualquer modo com threads. As threads auxiliares
só entram quando há menos workers que CPUs (`pam server.php`, que tem 1 worker,
ou `--workers` baixo), e aí há dois modos:

| `PAM_TLS_OFFLOAD` | O que as threads fazem | Quando usar |
| --- | --- | --- |
| não definida (padrão) | handshake e a criptografia de cada registro; o worker lê e escreve texto claro num socketpair | a maior vazão com poucos workers |
| `handshake` | só o handshake; a conexão volta ao worker, que cifra os registros | menos CPU por requisição e p99 menor, com alguma perda de vazão quando o worker já ocupa uma CPU inteira |

Medido com 1 worker PHP, 64 conexões keep-alive, `/plaintext` e 3 CPUs
(`benchmarks/core/profile/tls-modes.sh`): o modo `handshake` gastou de 34% a
47% menos CPU por requisição que o padrão e teve p99 menor, mas serviu de 13%
a 20% menos requisições por segundo, porque a thread do worker passa a cifrar
todos os registros. Com 1 worker por CPU, o TLS na thread do worker serviu mais
requisições por segundo que os dois modos. Qualquer outro valor de
`PAM_TLS_OFFLOAD` mantém o padrão.

## Health e métricas

O control plane do master não chama PHP:

- `/live`: o supervisor está vivo;
- `/startup`: a geração inicial terminou o boot;
- `/ready`: todos os workers desejados estão Ready/Busy e dentro do deadline. Os
  desejados são os workers HTTP mais os task workers (`--task-workers`): o boot e
  o reload já esperam os dois, e `desiredWorkers` no JSON soma ambos;
- `/metrics`: agrega métricas dos workers e identifica PID/geração/estado.
- `/diagnostics`: snapshot JSON versionado e limitado por worker.

No listener da aplicação, cada worker também responde `metricsPath` (padrão `/metrics`), mas só
para peers de loopback sem `X-Forwarded-For`, `Forwarded` ou `X-Real-IP` (um proxy reverso na
mesma máquina não conta como acesso local). Para um Prometheus em outra máquina, configure `metricsToken` (ou
`PAM_METRICS_TOKEN`) e envie `Authorization: Bearer <token>`; `metricsPublic => true` (ou
`PAM_METRICS_PUBLIC=1`) volta ao comportamento antigo, aberto a qualquer peer. Com `metricsToken`
configurado, o Bearer passa a ser exigido também de peers de loopback. Sem permissão, o caminho
segue para a aplicação como qualquer outra rota.

Os três probes preservam os campos históricos `healthy`, `generation`,
`desiredWorkers`, `readyWorkers` e `workers`, agora com `schemaVersion: 1`,
`surfaceCode: 1` e `resultCode` (`1` saudável, `2` não saudável). O `state` de
cada worker permanece inteiro (`1` iniciando, `2` pronto, `3` ocupado, `4`
drenando). Respostas são limitadas a 4096 workers e seguem
`docs/schemas/control-plane-health.schema.json`; estado interno inválido falha
fechado com HTTP 503 e um documento não saudável válido.

Sem `--admin-address`, o listener administrativo não existe. Em loopback, o
token é opcional; fora de loopback, o master recusa iniciar sem
`PAM_ADMIN_TOKEN` ou `PAM_ADMIN_TOKEN_FILE` contendo de 32 a 256 caracteres
ASCII sem espaços. A fonte por arquivo recusa symlinks, arquivos não regulares,
conteúdo acima do limite e aceita no máximo um newline final; definir as duas
fontes ao mesmo tempo falha. Quando o
token existe, todos os endpoints exigem `Authorization: Bearer`; `pam top` lê o
mesmo ambiente e envia o header automaticamente. O master armazena somente o
SHA-256 para comparação em tempo constante e tira a variável do ambiente que o PHP
vê (`getenv()`, `$_ENV`, `$_SERVER`). Os workers e o zygote são forks do master,
porém, e o `/proc/self/environ` deles ainda traz o valor de `PAM_ADMIN_TOKEN`; com
`PAM_ADMIN_TOKEN_FILE`, nenhum processo tem o token no ambiente. Prefira o arquivo
também fora de container. Injete o segredo pelo gerenciador do orquestrador, nunca
no código, imagem ou argumentos do processo. O control plane é HTTP: em tráfego entre hosts,
termine TLS/mTLS num sidecar ou use um túnel privado; o Bearer não substitui
confidencialidade de transporte. Restrinja também a rede administrativa. A readiness da
aplicação pode complementar, mas não substituir, `/ready`. Métricas importantes:

- `pam_http_requests_total`, `pam_http_errors_total`;
- `pam_http_client_disconnect_cancellations_total`, incrementado quando o
  cliente desaparece antes da resposta e o runtime cancela a execução PHP
  enfileirada ou suspensa;
- `pam_http_active_requests` e duração acumulada;
- bytes de request/response;
- hits, misses, stale, colapsadas, bytes e entradas do cache de página;
- conexões e mensagens WebSocket, backpressure;
- `pam_event_loop_lag_seconds` (maior lag atual entre os workers);
- `pam_event_loop_lag_max_seconds` e
  `pam_event_loop_lag_average_seconds` (pior valor desde o início e média
  ponderada por número de amostras);
- `pam_worker_event_loop_lag_seconds`,
  `pam_worker_event_loop_lag_max_seconds` e
  `pam_worker_event_loop_lag_average_seconds` (atribuição exata por worker,
  geração, PID e pool);
- `pam_pool_event_loop_lag_seconds` (maior lag atual por pool);
- `pam_pool_event_loop_lag_max_seconds` e
  `pam_pool_event_loop_lag_average_seconds` (máximo e média ponderada do pool);
- RSS, memória/peak PHP e Fibers;
- labels de worker, geração e PID.

O executor observa o canal pertencente à requisição HTTP. Quando o runtime descarta
esse canal após a desconexão, PAM derruba imediatamente o future em andamento;
o guard da dispatch cancela a Fiber e libera operações nativas associadas, em
vez de consumir o restante de `requestTimeoutMs`. O PHP recebe
`Pam\Http\RequestCancelled` onde a requisição espera; se o código de limpeza
esperar I/O de novo, cada espera também é cancelada, e depois de 64 delas a
requisição é esquecida (veja [runtime assíncrono](async-runtime.md)). Assim,
uma requisição abortada não segura a Fiber nem os sockets da limpeza no worker.
A métrica existe tanto no
worker standalone quanto agregada pelo control plane. Ela não conta timeouts do
servidor, respostas concluídas cujo socket falhou durante a escrita nem
cancelamentos explícitos da aplicação.

Todos os valores de label passam por um encoder Prometheus único antes da
exposição. Backslash, aspas e quebras de linha vindas de ambiente ou de um
arquivo de estado são escapados; um worker comprometido não consegue encerrar
o label e injetar outra série no scrape do control plane.

Logs HTTP são JSON em stderr quando `accessLog` está ativo; erros 5xx continuam
sendo registrados mesmo com ele desligado. Em tráfego alto, configure
`accessLogSampleRate` (por exemplo, `100`) e use `/metrics` para a visão agregada.

O `target` do log não leva valores de parâmetros sensíveis da query string.
Por padrão, o valor de `token`, `access_token`, `refresh_token`, `id_token`,
`jwt`, `code`, `state`, `password`, `secret`, `client_secret`, `api_key`,
`apikey`, `key`, `signature`, `sig`, `X-Amz-Signature`, `X-Amz-Security-Token` e
`X-Amz-Credential` sai como `[FILTERED]`: `GET /reset?token=abc&page=2`
vira `"target":"/reset?token=[FILTERED]&page=2"`. O nome é comparado como o PHP
o lê: sem diferenciar maiúsculas e minúsculas, depois do percent-decoding
(`to%6Ben`), sem os espaços do início, até um byte NUL, com `.` e espaço no
lugar de `_`, em cada chave de um nome de array (`user[password]`) e com um `[`
sem `]` lido como `_` (`api[key` é `$_GET['api_key']`). Como no PHP, só `&` separa
parâmetros: em `token=abc;resto`, o valor inteiro sai filtrado. Um `nome=valor`
depois de `;` dentro de um parâmetro também é filtrado, para quem lê o log
separando em `;`. `accessLogRedactQuery` controla isso:

- uma lista de nomes (`['token', 'session_id']`) substitui a lista padrão (cada
  nome é comparado sem diferenciar maiúsculas e minúsculas, com `.`, espaço e
  `[` lidos como `_`);
- `true` grava só o caminho, sem a query;
- `false` grava a query como chegou (o comportamento até a 2.2.39).

O filtro vale para o access log. O evento `RequestStart` dos diagnósticos, que o
`PAM_TRACE=1` grava no stderr, leva o alvo como chegou, com a query inteira:
ligue o `PAM_TRACE` só para depurar, e não em produção com tráfego real.

`Telemetry::log()` permanece explícito. O supervisor da máquina ou do container
deve coletar os logs e reiniciar o master caso ele próprio falhe.

Cada linha de log (um `error_log()` da aplicação, um registro JSON do runtime)
sai numa única `write(2)` no stderr que os workers dividem, então as linhas de
workers diferentes não se misturam. Um registro do runtime tem no máximo 4.095
bytes, mais a quebra de linha (`PIPE_BUF`), o tamanho que um pipe do systemd ou
do Docker mantém inteiro. Um registro maior mantém os campos, com a mensagem e
as strings do contexto cortadas numa fronteira de caractere, e
`"truncated": true`. Bytes que não são UTF-8 viram U+FFFD. Um `error_log()` da
aplicação maior que 4 KiB vai inteiro, mas num pipe pode se misturar com o de
outro worker: para registros grandes, use um arquivo, ou registre o detalhe por
partes.

`telemetryHeaders` habilita `x-request-id`, `traceparent` e `Server-Timing` nas
respostas. Ele é desligado por padrão para evitar formatação e bytes extras em
cada resposta; habilite quando a correlação distribuída for necessária. Um
`traceparent` W3C versão `00` válido conserva o trace ID e os flags, mas PAM cria
um span ID servidor distinto. Valores malformados, em maiúsculas, com IDs
zerados ou versões desconhecidas não são continuados, evitando representar o
cliente e o servidor como o mesmo span.

Trace IDs novos e span IDs vêm de `getrandom(2)` a cada request, sem relógio, PID
ou contador, e um trace novo sai com o flag aleatório da W3C Trace Context nível 2
(`02`) e o de amostrado (`01`) quando o sampler o escolhe: `03` com o sampler
padrão. Por isso a amostragem por razão no trace ID
(`OTEL_TRACES_SAMPLER=traceidratio`, o `probabilistic_sampler` do Collector)
recebe a taxa configurada, e réplicas com o mesmo PID não geram o mesmo trace.
Se o sistema não tiver bytes aleatórios, a request sai sem `traceparent` gerado
e o runtime avisa uma vez no stderr.

### Exportação OTLP/HTTP JSON

O runtime exporta spans HTTP diretamente para collectors OpenTelemetry quando
`OTEL_EXPORTER_OTLP_TRACES_ENDPOINT` (endpoint completo) ou
`OTEL_EXPORTER_OTLP_ENDPOINT` (recebe `/v1/traces`) está definido. Declare
`OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=http/json`. Uma configuração incompatível
impede o startup com erro acionável, evitando enviar JSON como se fosse
Protobuf.

```bash
OTEL_SERVICE_NAME=catalog-api \
OTEL_EXPORTER_OTLP_ENDPOINT=https://collector.example \
OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=http/json \
OTEL_EXPORTER_OTLP_HEADERS='authorization=Bearer%20token' \
pam server.php
```

São aceitos os controles padronizados `OTEL_BSP_MAX_QUEUE_SIZE` (2.048),
`OTEL_BSP_MAX_EXPORT_BATCH_SIZE` (512), `OTEL_BSP_SCHEDULE_DELAY` (5.000 ms) e
os timeouts de trace/global (10.000 ms). A fila usa `try_send`: collector lento
nunca segura uma resposta nem faz a memória crescer sem limite. Erros de rede e
429/502/503/504 recebem até três tentativas curtas. HTTP sem TLS só é permitido
para `localhost` e endereços loopback; endpoints remotos exigem HTTPS.

#### Amostragem na origem

O runtime lê `OTEL_TRACES_SAMPLER` e `OTEL_TRACES_SAMPLER_ARG`, com os nomes e
as regras dos samplers do SDK do OpenTelemetry. A decisão vale para a request
inteira: ela define o flag de amostrado do `traceparent` que o PHP recebe
(`$_SERVER['PAM_TRACEPARENT']` e o cabeçalho com `telemetryHeaders`) e decide se
o span de servidor é exportado. O SDK no PHP com um sampler `parentbased_*`
segue esse flag, então os spans da aplicação acompanham os do PAM.

| `OTEL_TRACES_SAMPLER` | Trace novo | `traceparent` de entrada válido |
| --- | --- | --- |
| `parentbased_always_on` (padrão) | amostrado | segue o flag do pai |
| `parentbased_always_off` | não amostrado | segue o flag do pai |
| `parentbased_traceidratio` | pela razão | segue o flag do pai |
| `always_on` | amostrado | amostrado |
| `always_off` | não amostrado | não amostrado |
| `traceidratio` | pela razão | pela razão, ignorando o pai |

A razão é `OTEL_TRACES_SAMPLER_ARG`, de `0` a `1` (padrão `1`). Um trace é
amostrado quando os 56 bits baixos do trace ID são pelo menos
`(1 - razão) × 2^56`, o limiar do `TraceIdRatioBased` da especificação: com
`0.1`, cerca de 10% dos traces novos. Prefira `parentbased_traceidratio`, que
respeita a decisão de quem chamou e mantém o trace inteiro, em vez de
`traceidratio`, cujo cálculo no SDK do PHP não é o mesmo.

```bash
OTEL_TRACES_SAMPLER=parentbased_traceidratio \
OTEL_TRACES_SAMPLER_ARG=0.1 \
OTEL_EXPORTER_OTLP_ENDPOINT=https://collector.example \
OTEL_EXPORTER_OTLP_TRACES_PROTOCOL=http/json \
pam server.php
```

As variáveis são lidas uma vez, na partida, e valem para todos os workers. O
nome do sampler não diferencia maiúsculas. Um nome desconhecido (por exemplo
`jaeger_remote`) ou uma razão inválida não impedem a partida: o runtime escreve
o evento `otel_traces_sampler_invalid` no stderr e usa o padrão da
especificação (`parentbased_always_on`, ou a razão `1`). Um trace não amostrado
continua com IDs e `traceparent`; ele só não é exportado. Flags reservados de um
`traceparent` de entrada não são repassados.

O payload inclui somente método, status e o template de rota validado. URL
concreta, query string e request ID não são exportados. Headers do collector
aceitam percent-encoding e nunca são escritos nos logs. Monitore
`pam_otlp_spans_exported_total`, `pam_otlp_spans_dropped_total`,
`pam_otlp_export_errors_total` e `pam_otlp_spans_rejected_total`.
Veja também a [matriz cross-surface e a certificação reproduzível do Collector](observability.md).

## Cache de página na borda (edge page cache)

O PAM traz um cache de página completo dentro da camada HTTP em C:
uma resposta armazenada é servida sem entrar no PHP (sem slot, sem Laravel),
como um Varnish embutido. É opt-in em dois níveis: o servidor precisa de
`responseCache: true` e cada resposta precisa pedir cache com headers padrão.

```php
// Qualquer handler: a resposta pede cache compartilhado por 10 minutos,
// aceita servir stale por mais 60 s enquanto revalida e recebe tags.
$response->header('Cache-Control', 'public, s-maxage=600, stale-while-revalidate=60')
         ->header('Pam-Cache-Tags', 'products,product:42');
```

Regras de armazenamento (todas obrigatórias):

- método GET (HEAD é servido a partir da entrada GET); requisições com
  `Range`, `Upgrade` ou corpo multipart nunca usam o cache;
- a requisição não tem `Cookie` nem `Authorization`, a menos que
  `responseCacheAllowCookies` / `responseCacheAllowAuthorization` sejam
  ligados explicitamente (somente quando as rotas cacheadas não dependem de
  sessão);
- a resposta tem `s-maxage=N` (ou `public` + `max-age=N`) com N > 0 e status
  em `responseCacheStatuses` (padrão 200, 203, 204, 300, 301, 308, 404, 410);
- a resposta não tem `Set-Cookie`, `private`, `no-store`, `no-cache`,
  `Pragma: no-cache`, `Vary: *` nem `Content-Range`. Uma resposta que deixa de
  ser cacheável remove a cópia armazenada daquela variante.

A chave é esquema + host + caminho + query normalizada + headers que mudam a
URL gerada pelo framework (`X-Forwarded-Host`, `X-Forwarded-Proto`,
`X-Forwarded-Port`, `X-Forwarded-Prefix`, `Forwarded`, ...), o que impede
envenenamento por headers fora da chave. A query só é reordenada quando todos
os nomes são simples e únicos (o `$_GET` não depende da ordem);
`responseCacheIgnoredQueryParams` (`utm_*`, `gclid`) remove parâmetros de
rastreamento. Cada header listado no `Vary` da resposta precisa coincidir
byte a byte; `Vary: Cookie` só faz sentido com cookies liberados e mantém uma
cópia por sessão. `Accept-Encoding` é negociado pelo próprio cache.

Comportamento:

- **Memória limitada**: LRU por bytes (`responseCacheMaxBytes`, padrão 64 MiB)
  e por entradas (`responseCacheMaxEntries`), com teto por objeto
  (`responseCacheMaxObjectBytes`, 8 MiB) e no máximo 16 variantes por URL. O
  limite vale por worker: o total é workers × `responseCacheMaxBytes`.
- **Compressão prévia**: corpos textuais ≥ 1 KiB ganham cópias brotli e gzip,
  geradas fora do event loop, uma por vez por worker (sob carga a entrada é
  servida sem compressão em vez de acumular CPU).
- **ETag/304**: a entrada guarda o `ETag` da aplicação ou gera um forte;
  `If-None-Match` e `If-Modified-Since` recebem 304 direto do cache. Em um
  miss, os headers condicionais chegam ao PHP normalmente; um 304 da aplicação
  não é armazenado nem remove a cópia, e a próxima resposta completa preenche
  o cache.
- **Single flight**: misses concorrentes da mesma URL executam o PHP uma vez;
  os demais esperam e recebem a cópia. URLs que responderam não cacheável não
  colapsam por 10 s (hit-for-miss).
- **stale-while-revalidate**: dentro da janela, a resposta stale sai na hora e
  uma única requisição em segundo plano revalida. Uma revalidação que falha com
  5xx mantém a cópia stale.
- `Cache-Control: no-cache` do cliente pula a leitura mas pode renovar a
  entrada. `X-Pam-Cache: HIT|STALE|MISS|BYPASS` identifica o caminho
  (`responseCacheStatusHeader: false` desliga).

### Purge

- PHP: `pam_cache_purge(array $tags = [], array $urls = [], bool $all = false)`
  purga o worker atual na hora e publica para os demais. URLs aceitam
  `/products/42`, `/products/*` (prefixo) e `https://host/caminho?query`; sem
  query, todas as queries do caminho são purgadas.
- CLI: `pam cache:purge --tag=products --url=/home --all [--log=PATH]`.
- HTTP: com `responseCachePurgePath` e `responseCachePurgeSecret` (≥ 32 bytes),
  `POST` com `Authorization: Bearer ...` e `{"tags":["products"]}`,
  `{"urls":["/home"]}` ou `{"all":true}`.

Purges chegam aos outros workers por um log de invalidação append-only que
todos leem a cada 100 ms. Em `pam start` o supervisor cria um log privado; para
que filas, Artisan e `pam cache:purge` alcancem os workers, configure um caminho
estável em `responseCacheInvalidationLog` (o pam-octane usa
`storage/framework/cache/pam-page-cache.log`). O log é rotacionado ao passar de
1 MiB e a rotação purga tudo, então nenhuma linha perdida mantém página velha.
Uma busca iniciada antes de um purge nunca é armazenada depois dele.

O modo antigo continua: `responseCachePaths` cacheia caminhos explícitos com
`responseCacheTtlMs`/`responseCacheStaleWhileRevalidateMs` mesmo sem headers,
e `responseCacheVaryHeaders` entra sempre na chave (`Authorization`, `Cookie` e
`Set-Cookie` são recusados).

Métricas Prometheus (por worker e agregadas pelo control plane):
`pam_http_response_cache_hits_total`, `_misses_total`, `_stale_total`,
`_collapsed_total`, `_revalidations_total`, `_not_modified_total`,
`_stores_total`, `_evictions_total`, `_purges_total`,
`_purged_entries_total`, `_bypass_total`, `_uncacheable_total` e os gauges
`pam_http_response_cache_entries` e `pam_http_response_cache_bytes`.

As latências HTTP são expostas como histograma Prometheus em
`pam_http_request_duration_seconds`, incluindo contagem, soma e buckets de
100 µs até 5 s. Memória PHP, pico de memória, Fibers, RSS e atraso do event loop
também são publicados sem acessar o runtime PHP fora de sua thread proprietária.
O control plane soma contadores e memória, mas usa o máximo — não a soma — para
lag do event loop, tanto no cluster quanto em cada pool. Isso preserva a unidade
de tempo e torna visível um único worker bloqueado sem diluir o sinal. As séries
por worker localizam o processo afetado sem inferir a causa: lag alto
pode vir de I/O síncrono, CPU intensa ou outra pausa do scheduler. Investigue o
PID/geração indicado antes de atribuir o evento a uma syscall específica.

### Métricas por rota Laravel

Ative `routeMetrics` (ou `PAM_ROUTE_METRICS=true` no pacote Octane) para receber
contadores e histogramas com `method`, template da rota e status. O pacote usa o
template do router, como `/users/{user}`, nunca a URL concreta, e o runtime
remove o header de transporte antes de responder. `routeMetricsMaxEntries`
(padrão 256) limita a cardinalidade; observações excedentes são contabilizadas
em `pam_http_route_metrics_overflow_total`. A funcionalidade é opt-in para que
aplicações que não coletam métricas não paguem locks nem resolução de rota no
hot path.

### I/O cooperativo e isolamento

`Pam\Http\Client` e `Pam\Redis\Client` usam as primitivas de socket do PAM:
DNS, connect, read e write suspendem somente a Fiber atual enquanto o event loop atende
outras requisições. O cliente Redis implementa RESP2, pipeline, autenticação,
seleção de database, limites de resposta, timeout e cancelamento; respostas
malformadas ou excessivas encerram a conexão.

Drivers PDO tradicionais são bloqueantes. Para consultas legadas ou
deliberadamente pesadas, `Pam\Database\IsolatedPdoPool` oferece workers de
processo limitados, fila limitada, timeout e limite de resultado. DSN,
credenciais, SQL e parâmetros seguem pelo stdin, não pela linha de comando, e a
Fiber aguarda cooperativamente. Esse pool privilegia isolamento e responsividade;
para consultas pequenas e de altíssimo volume, continue usando o pool persistente
do driver Laravel até existir um protocolo de banco totalmente nativo no event loop.

`Pam\Task\ProcessPool` permanece disponível para CPU, ferramentas externas e
outros trabalhos bloqueantes, também com concorrência e output limitados.

### Pools especializados de Laravel

Endpoints caros ou com perfis de memória diferentes podem usar processos Laravel
persistentes independentes. O ingress público faz streaming e reutiliza conexões
internas; uma instância do PHP embutido nunca executa duas requisições ao mesmo tempo.

```bash
pam octane:start \
  --ingress-address=0.0.0.0:8000 \
  --pool=api=8@/api,/graphql \
  --pool=web=4@*
```

O prefixo respeita segmentos (`/api` não captura `/apix`), a correspondência mais
específica vence e deve existir exatamente um fallback `*`. Cada grupo tem heap,
OPcache, container Laravel, listener loopback e ciclo de restart próprios. Dentro
do PHP, `PAM_WORKER_POOL` contém o nome selecionado. No modo atual, TLS e HTTP/3
devem terminar no edge/reverse proxy; o tráfego entre ingress e pools permanece
HTTP no loopback. Upgrades
WebSocket são tunelados de ponta a ponta. O control plane inclui o pool em
`pam_cluster_worker_info` e publica workers, requests, errors, requests ativos,
RSS e memória PHP agregados por `pool`.

## Capacidade e segurança

O [checklist de produção](security-checklist.md) lista todos os defaults de
segurança e o que configurar antes de expor a aplicação.

- Cada worker aceita até `maxConnections` conexões (padrão: `ulimit -n` menos 256
  descritores reservados ao PHP). Acima disso ele para de aceitar e as conexões
  novas esperam na fila do kernel ou vão para outro worker, em vez de esgotar os
  descritores.
- Defina body, headers, tempo de leitura e mensagens WebSocket conforme o produto.
- Rate limiting usa token bucket local por worker; para política global, aplique-a
  no edge ou em um middleware com storage distribuído. Um cliente IPv6 conta pela
  rede (`rateLimitIpv6Prefix`, /56 por padrão), porque um provedor entrega a cada
  cliente uma rede inteira, e não um endereço. Use 64 se cada cliente seu tiver a
  própria /64 dentro de uma /56 compartilhada, ou 128 para contar por endereço.
- CORS não substitui autenticação e autorização.
- Preflight CORS (`OPTIONS` com `Origin` e `Access-Control-Request-Method`): com
  `corsOrigins` configurado, o transporte responde `204` com os headers da política
  do runtime, como antes. Sem `corsOrigins`, o preflight chega à aplicação, e o
  middleware de CORS dela (por exemplo o `CorsMiddleware` do Nimbus) decide métodos,
  headers, credenciais e max age. Use um dos dois, não ambos.
- Use autenticação WebSocket antes de registrar handlers e um adapter Redis/NATS
  quando houver mais de um worker/nó. O `pam start` sobe um worker por núcleo por
  padrão. Sem adapter, um emit feito numa requisição HTTP só chega aos sockets do
  worker que atendeu essa requisição, e o servidor avisa uma vez no log quando há
  mais de um worker. O adapter Redis Streams funciona com o binário oficial, sem a
  extensão phpredis (ele usa o cliente RESP do runtime, ou o `\Redis` quando a
  extensão está carregada):
  `(new \Pam\WS\Server())->adapter(new \Pam\WS\RedisStreamsAdapter('127.0.0.1', 6379, 'app'))`
  (host, porta e nome do stream; também aceita `password:`, `username:`,
  `database:` e `tls: true`). Cada worker abre até 2 conexões com o Redis no
  primeiro uso (a leitura do adapter e os emits das requisições HTTP); a conexão
  do boot só confere o servidor e fecha, então o zygote pós-boot continua ligado.
  O adapter NATS (`new \Pam\WS\NatsAdapter('127.0.0.1', 4222, 'app')`; também
  aceita `token:`, `username:`, `password:` e `tls: true`) assina o assunto já no
  boot. Antes do fork do zygote ele fecha essa conexão, e cada worker assina de
  novo na própria conexão logo depois do fork, antes de aceitar sockets: o NATS
  não guarda histórico, então assinar só no primeiro uso perderia o que os
  outros workers publicassem nesse meio-tempo.
  Com adapter,
  cada worker que tem uma sessão aberta lê o adapter a cada `websocketAdapterPollMs`
  (padrão 100 ms; `0` desliga e o worker só lê em eventos e no heartbeat; desde a
  2.2.30, antes o worker só lia em eventos e no heartbeat). Se o
  Redis ou o NATS cair, o worker registra o erro e pausa a leitura e a publicação
  por 1 s a 30 s, sem falhar os eventos dos sockets nem o `emit()`. Nesse
  intervalo, os eventos chegam só aos sockets do próprio worker, e a linha
  `WebSocket adapter publish recovered` diz quantos foram. Um canal ou payload que
  o adapter recusa (`LogicException`) continua falhando o `emit()` que o enviou,
  antes de entregar o evento a qualquer socket.
- Configure `websocketResumeSecret` por secret manager, com pelo menos 32 bytes;
  rotacionar o segredo invalida tokens de retomada existentes.
- O upgrade de `/ws` com `Origin` de outro site recebe `403` (proteção contra Cross-Site
  WebSocket Hijacking). São aceitos o próprio host, as origens de `websocketOrigins` (ou
  `PAM_WEBSOCKET_ORIGINS`, separado por vírgula; vazio usa `corsOrigins`; `*` libera todas) e
  clientes sem `Origin`, que não são navegadores.
- Mensagem WebSocket inválida do cliente (não é JSON, não é objeto, sem `event`, evento sem
  handler, id de ack que não é string nem inteiro, binário sem handler) recebe o evento `error`
  e gera uma linha `warning` (`Invalid WebSocket message`), com o nome do evento cortado em
  128 bytes. A 11ª em 60 s fecha o socket com 1008 (*policy violation*) e gera uma última linha
  `warning`. Exceção lançada pelo handler da aplicação continua `error` e não conta para o
  limite. Um alerta por taxa de `error` não dispara com cliente que manda lixo (desde a 2.2.33).
- Mova CPU e chamadas bloqueantes para `ProcessPool`; acompanhe event-loop lag.
- Mantenha `exposeErrors => false`, ajuste `gcCollectCyclesEvery` e
  `gcMemCachesEvery` a partir de um soak test, e use
  `--max-requests` como segunda barreira contra fragmentação de terceiros.
- Limite Fibers em voo com `maxConcurrentRequests` e memória de streaming com
  `responseStreamQueueCapacity`; não dimensione essas filas como cache.
- Todas as requisições de um worker dividem o mesmo `memory_limit`, e estourá-lo recicla o worker
  com tudo o que está em voo. `maxInflightBodyBytes` (padrão: um quarto do `memory_limit`;
  `PAM_MAX_INFLIGHT_BODY_BYTES` sobrescreve, `0` desliga) limita os bytes de corpo que o PHP segura
  ao mesmo tempo; acima disso a requisição espera até `requestTimeoutMs` e recebe `503`.
- HTTP/2 (h2c com prior knowledge e TLS com ALPN `h2`) usa `http2MaxConcurrentStreams` (padrão
  256 streams por conexão), `http2StreamWindowBytes` (padrão 1 MiB por stream, contra 64 KiB do
  protocolo, para corpos de upload não esperarem um `WINDOW_UPDATE` a cada 64 KiB) e
  `http2ConnectionWindowBytes` (padrão 4 MiB, dividido entre os streams da conexão). Janelas
  fora de 64 KiB a 2 GiB são ajustadas ao limite do protocolo.
- Defina `maxResponseBytes` e `maxResponseChunkBytes` conforme os maiores downloads
  legítimos. O chunk não pode ser maior que o total. Streams acima do teto falham
  no transporte e desconexões cancelam a Fiber/cleanup.
- Mantenha `leakDetectionSampleRate` ativo em produção (por exemplo, `1024`) e
  ajuste `leakThresholdBytes` depois do aquecimento real da aplicação.
- Rode `c/tests/stress/soak.sh` (RSS por worker) e um soak com o conjunto real de
  pacotes Composer antes de cada release importante.

## Instalação como serviço ou container

`packaging/pam.service` aplica hardening do systemd e usa usuário dinâmico. Use a
instalação oficial acima para criar `/usr/local/bin/pam`, publique a aplicação
legível em `/srv/pam/current`, instale a unit e valide antes de iniciar:

```bash
sudo install -d -m 0755 /etc/pam
sudo tee /etc/pam/pam.env >/dev/null <<'EOF'
PAM_ENTRYPOINT=pam.php
PAM_WORKERS=8
PAM_MAX_REQUESTS=1000000
APP_ENV=production
APP_DEBUG=false
EOF
sudo cp packaging/pam.service /etc/systemd/system/
sudo systemctl daemon-reload
sudo systemctl enable --now pam
curl --fail http://127.0.0.1:3010/ready
```

O systemd cria `/var/lib/pam` com ownership do usuário dinâmico e o host Laravel
o usa como `storage_path()`. O código e `bootstrap/cache` permanecem somente
leitura durante a execução; gere caches e o manifesto de pacotes na etapa de
deploy, antes de iniciar ou recarregar o serviço.

O `Dockerfile` da raiz do repositório `push-in/pam` gera a imagem do runtime. Não há
imagem publicada com esse nome: gere-a a partir da tag da versão que você usa, por
exemplo `git checkout v2.2.29 && docker build -t pam-runtime:2.2.29 .`. A imagem
multi-stage pode então receber a aplicação por uma imagem derivada:

```dockerfile
FROM pam-runtime:2.2.29
COPY --chown=10001:10001 . /app
CMD ["start", "index.php", "--workers", "4", "--admin-address", "0.0.0.0:3010"]
```

Esse bind externo exige um secret em runtime. Prefira montar um secret somente
leitura e apontar `PAM_ADMIN_TOKEN_FILE=/run/secrets/pam-admin`; a variável direta
permanece disponível onde secret files não existem. Para uma chamada manual, use
`curl -H "Authorization: Bearer $PAM_ADMIN_TOKEN" http://127.0.0.1:3010/ready`.

Para PAM Octane, use o Artisan como entrypoint do worker e mantenha tanto a
porta HTTP quanto o control plane explícitos:

```dockerfile
FROM pam-runtime:2.2.29
COPY --chown=10001:10001 . /app
CMD ["start", "artisan", "--workers", "4", "--max-requests", "100000", \
     "--admin-address", "0.0.0.0:3010", "--", \
     "pam:octane", "--host=0.0.0.0", "--port=8000"]
```

A unit pronta em `packaging/pam-octane.service` aplica o mesmo contrato com
`DynamicUser`, filesystem somente leitura e storage Laravel gravável. Comandos
one-shot (`pam -r`, `pam artisan`) rodam com o HOME somente leitura: sem
diretório de cache gravável e só do usuário, seguem sem o file cache do OPcache
(veja [One-shot runs and the OPcache file cache](cli.md#one-shot-runs-and-the-opcache-file-cache)). Filas,
Horizon e scheduler continuam em units separadas.

Um proxy Caddy mínimo termina TLS e mantém o control plane inacessível ao
público:

```caddyfile
example.com {
    reverse_proxy 127.0.0.1:8000 {
        health_uri /api/ping
        health_interval 10s
    }
}
```

Use `127.0.0.1:3010/ready` diretamente no supervisor/orquestrador. Não encaminhe
`/live`, `/ready`, `/startup` ou `/metrics` pelo virtual host público.

Para um diretório autocontido, execute
`pam build --entry index.php --output dist`. O bundle leva a configuração PHP do
PAM que gerou o build: `etc/php.ini`, `etc/conf.d/` (os `.ini` que carregam as
extensões compartilhadas), `lib/php/extensions/` e, numa distribuição instalada,
as bibliotecas privadas de `lib/`. Leva também o prelúdio do runtime
(`share/pam/runtime/`) e, no build estático do Linux x86_64, os dados do ICU
(`share/pam/icu/`, uns 29 MB), que ficam fora do binário: sem eles o `intl`
carrega, mas `NumberFormatter` e `IntlDateFormatter` lançam exceção. Num bundle
feito pela 2.2.29, copie `<instalação>/share/pam/icu` para `<bundle>/share/pam/icu`. O `bin/pam-run` do bundle exporta `PHPRC`,
`PHP_INI_SCAN_DIR` e `PAM_EXTENSION_DIR` apontando para essas cópias (como o
launcher da distribuição; `PAM_PHP_INI_SCAN_DIR` acrescenta diretórios), e o
manifesto registra `phpIni`, `phpIniScanDirs`, `phpExtensionDir` e o SHA-256 de
todos os arquivos. O host ainda precisa ter ABI Linux compatível; para eliminar
também essa variação, prefira a imagem. O bundle não leva o CLI: rode `pam doctor`
no projeto, antes do `pam build`, e confira o artefato final subindo a aplicação
num ambiente limpo, por exemplo `env -i HOME=/tmp/pam-smoke PATH=/usr/bin:/bin dist/bin/pam-run`.

## Diagnóstico operacional

```bash
pam top http://127.0.0.1:3010 --iterations 60 --interval-ms 1000 --lag-warn-ms 10
pam top http://127.0.0.1:3010 --iterations 60 --json > pam-top.ndjson
pam diagnostics index.php
pam heap index.php
pam fibers index.php
pam connections index.php
pam profile index.php
PAM_TRACE=1 pam trace index.php
```

`pam profile` e `pam trace` carregam o script e imprimem o mesmo snapshot do
`pam diagnostics`, do processo que acabou de subir. Eles não atendem requisições,
então o ring buffer de eventos sai vazio (`events: []`). Para observar um servidor
em produção, use `pam top` e o `/diagnostics` do control plane enquanto ele roda.

`pam top` inclui as séries de cluster, pool e worker. Por padrão, lag atual de
worker igual ou superior a 10 ms recebe marcador textual `[warn]` além da cor,
preservando leitura em terminais sem cor e por tecnologias assistivas. Ajuste o
limiar entre 1 e 60000 ms com `--lag-warn-ms`; máximo e média permanecem visíveis
como contexto, mas apenas o valor atual dispara o alerta para evitar alarmes
permanentes por um pico histórico já encerrado.

Para automação, `--json` deixa de interpretar o texto Prometheus e consulta o
endpoint local versionado `/diagnostics`. Cada amostra é emitida e descarregada
imediatamente como uma linha NDJSON: `resultCode` vale `1` quando nenhum worker
atingiu o limiar e `2` quando há alerta. Cada worker traz identidade
`workerId`/geração/PID/pool, `lifecycleCode` (`1` iniciando, `2` pronto, `3`
ocupado, `4` drenando), `resultCode` (`1` operacional, `2` requer atenção) e lag
atual/máximo/médio em microssegundos. O consumidor
rejeita campos desconhecidos, códigos inválidos, versões incompatíveis, respostas
acima de 1 MiB e mais de 4096 workers. Os contratos estão em
`docs/schemas/control-plane-diagnostics.schema.json` e
`docs/schemas/top-sample.schema.json`. O endpoint `/metrics` permanece compatível
e atende o modo humano e o Prometheus.

Os comandos locais carregam a aplicação e mostram memória/GC, resources, Fibers,
conexões, perfis e o ring buffer de eventos. `top` lê apenas o control plane e não
entra na Zend Engine. Trace e profile são opt-in para não adicionar trabalho ao
caminho crítico normal.

## Gate de release

```bash
scripts/build-c.sh cli-lint edge-test data-test cluster-test ws-test uring-test
PAM_BIN="$PWD/c/build/bin/pam" tests/e2e/run.sh
c/tests/stress/run-all.sh quick
compat/composer-smoke/vendor/bin/phpstan analyse -c compat/composer-smoke/phpstan.neon --no-progress
compat/laravel-smoke/vendor/bin/phpstan analyse -c compat/laravel-smoke/phpstan.neon --no-progress
compat/composer-smoke/vendor/bin/phpunit -c compat/composer-smoke/phpunit.xml
./c/build/bin/pam test compat/composer-smoke --phpunit --colors=never
./c/build/bin/pam test compat/composer-smoke --pest
./c/build/bin/pam composer audit --working-dir=compat/composer-smoke --locked
./c/build/bin/pam composer audit --working-dir=compat/laravel-smoke --locked
pam doctor
```

Em um workspace Product, `pam package` cria um manifesto determinístico para os
artefatos Server, Native e Desktop. Se existirem relatórios visuais, os modos
claro e escuro precisam estar completos: o manifesto vincula o contrato de
tokens, os dois relatórios semânticos e as quatro capturas por SHA-256.
`pam release:verify` relê os arquivos, rejeita symlinks, paths não canônicos,
adulteração e certificação parcial. Consulte
[Product visual evidence](product-visual-evidence.md) para os comandos de
captura e os nomes portáveis exigidos.

Artefatos destinados a uma afirmação de instalação, atualização ou rollback em
host limpo devem seguir o contrato de
[evidência de distribuição assinada](distribution-evidence.md). Valide o
manifesto e os bytes referenciados offline com
`pam distribution:verify evidence/distribution.json`; compilação de fonte ou um
JSON sem assinatura Ed25519 válida não satisfaz esse gate.
O job protegido deve produzir primeiro um draft, finalizar instalador e SBOM, e
somente então executar `pam distribution:sign` com uma seed base64 de 32 bytes
em arquivo privado. A saída é create-new e nunca contém a chave privada.

O workflow semanal repete auditoria, soak de RSS e smoke de shutdown sob Valgrind.
Um resultado verde reduz riscos conhecidos, mas não prova ausência absoluta de
vazamentos em extensões ou pacotes Composer carregados pela aplicação.

## Deploy com readiness e rollback

1. publique código e `vendor` em um diretório versionado novo;
2. troque o symlink/current de forma atômica;
3. envie SIGHUP ao master;
4. aguarde métricas/readiness da nova geração e mantenha retry de requests
   idempotentes no edge;
5. mantenha rollback apontando o symlink para a versão anterior e repita o HUP.

Conexões WebSocket antigas são drenadas/encerradas com a geração antiga. Clientes
devem usar reconexão e reenviar `sessionId` e `resumeToken`; eventos que exigem garantia precisam
de persistência/ack no domínio, não apenas do socket em memória.

Os listeners `SO_REUSEPORT` pertencem ao master e passam de uma geração à seguinte
(veja [Reciclagem sem perda](#reciclagem-sem-perda-make-before-break)), então o
reload não reseta conexões na fila do kernel. O teste de contrato
`reloads_under_load_without_failed_requests` (`tests/contracts/cluster.py`)
recarrega o cluster sob carga sem retry e exige zero falhas.

Durante o drain, PHP vê `pam_draining() === true`: a readiness da aplicação
(`Nimbus\Health\HealthEndpoints`) responde 503 enquanto as requisições em andamento
terminam. Imagem Docker do skeleton, chart Helm, dimensionamento e runbooks estão em
[Operação em produção do Nimbus](nimbus/operacao.md).
