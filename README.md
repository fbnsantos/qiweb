# qivolt.com

Site da QIVOLT em **PHP + SQLite**, sem frameworks nem Composer, no mesmo modelo do `fbnsantosSI`:
front end público e um backoffice em `/admin` para editar a página inicial e as outras páginas,
ver as estatísticas de visitantes e atualizar o site a partir do GitHub.

Requisitos: PHP 8.1+ com `pdo_sqlite`, `mbstring`, `fileinfo`, `dom` (e `gd`, opcional, para reduzir imagens grandes).

## Estrutura

```
index.php        ← router (a pasta do projeto é a raiz web)
git.php          ← deploy automático (webhook do GitHub)
assets/          ← CSS/JS
uploads/         ← imagens enviadas no backoffice (fora do git)
app/             ← lógica e vistas (não acessível pela web)
app/seed.php     ← conteúdo inicial, copiado de qivolt.com
data/            ← base de dados SQLite e registos (fora do git)
config.php       ← configuração e segredos (copiar de config.sample.php; fora do git)
```

## Backoffice (`/admin`)

| Menu | O que faz |
|---|---|
| Painel | Visitas de hoje e dos últimos 30 dias, versão instalada, avisos |
| Página inicial | Título, linha pequena, lema e frase do topo + o texto, num editor visual |
| Páginas | Criar, editar e apagar as outras páginas (menu, endereço, descrição para o Google) |
| Contactos | Pedidos enviados pelo formulário de contacto (página "Work with us"): ler, responder por email, marcar como tratado, apagar |
| SEO | Avisos por página (descrição, título, texto), indexação, verificação Google/Bing, imagem de partilha e ficheiros gerados |
| Aspeto | Tema do site: **Escuro** (o original), **Claro** (brancos e cinzentos) ou **Personalizado** (cores, tipo de letra, cantos e grelha do topo à escolha) |
| Estatísticas | Visualizações e visitantes por dia, páginas mais vistas, origens, países, dispositivos, robôs, erros 404 |
| Euromilhões | Atualizar as chaves (JSON da [euromilhoes-api](https://github.com/LDinisPT/euromilhoes-api)), forçar a análise, escolher o n.º de simulações Monte Carlo e ligar/desligar a página pública `/euromilhoes` |
| QiLink | Apps peer-to-peer: apps registadas e origens, utilizadores, dispositivos, STUN e limites (ver [QiLink](#qilink-qilink)) |
| Imagens | Biblioteca de imagens e PDF |
| Definições | Nome e idioma do site, rodapé, email de aviso de contactos |
| Atualizar (git) | `git fetch` + `git reset --hard origin/main`: põe o servidor igual ao GitHub |

A página inicial é desenhada a partir do texto: duas ou mais secções seguidas com "Título 2" ficam lado a lado
como cartões; uma linha horizontal separa blocos; o último bloco fica centrado, com a citação em destaque.

As estatísticas são contadas pelo próprio site, sem cookies nem serviços externos e sem guardar IPs
(o visitante é um hash diário). Robôs e visitas com sessão iniciada no backoffice não contam.

### Módulo Euromilhões

Os sorteios ficam na tabela `euro_draws`; a análise (`app/euro.php`) corre só no backoffice e o resultado fica em
`data/euromilhoes.json`, que a página pública `/euromilhoes` lê (o link aparece sozinho no rodapé). Inclui:
frequências de números e estrelas (estrelas só desde 27/09/2016, quando passaram a 1–12), correlações phi entre
números, pares e trios, intervalos entre saídas (χ² contra a lei geométrica), chaves repetidas completas e parciais,
entropia e teste de sequências, χ² de uniformidade, autocorrelação (Ljung–Box), comparação com histórias simuladas
por Monte Carlo (1 000 histórias ≈ 3 milhões de sorteios, ~10 s) e deteção de enviesamentos com correção de
Holm-Bonferroni. No fim, um "terreno de impactos" animado (`assets/euro-terrain.js`, a partir de
`/euromilhoes/draws.json`): cada chave atinge um mapa 50×50 (pares de números) e 12×12 (estrelas) com crateras de
raio igual à distância mínima à chave anterior; dá para repetir a história, comparar com sorteios aleatórios e ver os
recordes. O terreno, os recordes, os "locais de aterragem" (chaves menos atingidas do que o acaso previa, por pesquisa
exaustiva) e o teste da hipótese "zonas calmas saem mais" são calculados no backoffice; a página só anima.
Há um segundo mapa, por número de ordem da chave (1-2-3-4-5 = 0 … 46-47-48-49-50 = 2 118 759, linha a linha num
quadrado de 1456×1456; estrelas: 66 pares num 9×9), com a mesma análise (terreno em blocos de 28×28 no servidor). Por fim, dois modelos de machine learning em PHP
(processo de impactos tipo Hawkes nas 8×8 zonas do mapa por número de ordem e regressão logística por número), treinados
nos primeiros 60 % dos sorteios e avaliados nos restantes, que nunca viram, contra o acaso. As chaves não se atualizam sozinhas: use "Atualizar chaves" depois dos sorteios de terça e sexta.

## QiLink (`/qilink`)

Diretório e sinalização para apps peer-to-peer. O site **não guarda dados das apps nem ficheiros**: só contas (email),
dispositivos aprovados com as suas chaves públicas, e passa as mensagens curtas que dois dispositivos trocam para abrirem
uma ligação direta (WebRTC). Depois os dados vão de dispositivo para dispositivo, cifrados.

| Endereço | O que é |
|---|---|
| `/qilink` | PWA de gestão: entrar com o email (código de 6 algarismos por email), aprovar dispositivos/apps, mudar o nome, revogar |
| `/qilink/demo` | App de demonstração: chat direto entre dois dispositivos seus (`?profile=2` simula um segundo dispositivo no mesmo browser) |
| `/qilink/sdk.js` | SDK para programadores (ver abaixo) |
| `/qilink/api/…` | API JSON usada pela PWA e pelo SDK |
| `/admin/qilink` | Backoffice: apps registadas e origens autorizadas, utilizadores (bloquear), dispositivos (revogar), STUN, limite de dispositivos |

**Apps abertas:** qualquer site pode usar o SDK com o seu `appId` (CORS aberto; a API só usa tokens e chaves por dispositivo). A app é criada no primeiro emparelhamento e a origem do site fica guardada: ao aprovar, a PWA mostra "app X em site.exemplo", e cada dispositivo só vê pares do mesmo utilizador, da mesma app **e da mesma origem** (outro site com o mesmo `appId` não os vê). No backoffice pode-se, opcionalmente, registar uma app com origens para a restringir a esses sites.

**Como um dispositivo entra:** o SDK gera um par de chaves ECDSA P-256 no browser (a privada não é exportável e fica no IndexedDB),
pede emparelhamento e mostra um código `ABCD-EFGH`. O utilizador aprova-o na PWA. O dispositivo recebe um token de 30 dias e,
quando expira, renova-o assinando um desafio com a sua chave. As ofertas WebRTC também vão assinadas, e o outro lado verifica-as.

```html
<script src="https://qivolt.com/qilink/sdk.js"></script>
<script>
  const qi = await QiLink.init({ appId: 'my-app' });          // não precisa de registo: a app nasce no primeiro emparelhamento
  qi.on('pairing', ({ code, url }) => …);                       // mostrar o código / link para aprovar
  qi.on('peers', (peers) => …);                                 // outros dispositivos do mesmo utilizador nesta app
  qi.on('connection', (conn) => conn.on('message', console.log));
  const conn = await qi.connect(peers[0].id);                    // ligação direta
  conn.send({ hello: 'world' });                                // texto, objetos (JSON) ou binário
  await conn.sendFile(ficheiro);                                // ficheiros (ZIP ou outros), em partes de 64 KB, com SHA-256
  conn.on('file', ({ name, blob, verified }) => …);              // ficheiro recebido (fica só no dispositivo)
</script>
```

Fase 1 (feita): contas, dispositivos, aprovação, presença, sinalização, SDK e backoffice. Envio de ficheiros entre dispositivos
(parte da fase 3) também já funciona: cada ficheiro vai num canal próprio, com progresso e verificação SHA-256 (até 256 MB);
o recetor guarda-o em memória até ao fim (máximo 2 GB) e a demo oferece-o para descarregar. Nesta fase cada dispositivo só vê os
dispositivos **do mesmo utilizador e da mesma app**. Próximas fases: partilhas entre utilizadores, ficheiros ZIP entre dispositivos,
relay TURN e créditos, portal de programadores.

**Relay (TURN):** quando não há caminho direto (algumas redes móveis e de empresa, Wi-Fi que isola dispositivos ou routers sem
*hairpinning*), a ligação pode passar por um servidor TURN. É só o último recurso e continua cifrada de ponta a ponta (DTLS).
- Backoffice → QiLink: endereços TURN do site, com credenciais temporárias por dispositivo (coturn com `use-auth-secret` e
  `static-auth-secret` igual ao segredo) ou fixas (serviços geridos). A HostGator partilhada não corre TURN: use um VPS.
- PWA → Relay: cada utilizador escolhe "só quando preciso" ou "nunca", e pode indicar o seu próprio servidor TURN.
- SDK: `QiLink.init({ relay: 'auto' | 'never' | 'always' })` ('always' esconde o IP de cada dispositivo do outro).

**Relay HTTP (sem TURN):** se a ligação direta falhar, o SDK passa sozinho a trocar os dados pelo próprio servidor PHP
(`POST /qilink/api/relay/send`; as mensagens vêm no mesmo *polling* de `/signals`). Os dispositivos acordam uma chave
com ECDH efémero, assinado com a chave de identidade de cada um, e cifram tudo com AES-GCM (com contador anti-repetição):
o servidor só guarda texto cifrado, por pouco tempo (apagado quando o outro lê, ou ao fim de 30 min) e com limites
(256 KB por mensagem, 400 mensagens / 12 MB pendentes por dispositivo). É mais lento (≈ 0,6–2 s) e pensado para mensagens
e ficheiros pequenos (até 8 MB). Os dois dispositivos têm de estar abertos ao mesmo tempo (não há entrega a dispositivos offline).
- SDK: `QiLink.init({ httpRelay: 'auto' | 'never' | 'always' })` ('auto' = direto primeiro, relay HTTP se falhar); `conn.relayed` é `true` nessas ligações.
- Backoffice → QiLink → Definições: caixa "Relay HTTP" para o desligar.

**Email:** os códigos de entrada saem pelo SMTP configurado em Definições → Email (conta de email do cPanel; há um botão de teste
e o resultado do último envio fica à vista). Sem SMTP usa o `mail()` do PHP, que em muitos alojamentos não entrega.

Notas: a sinalização usa *polling* HTTP (2 s; 0,6 s enquanto uma ligação abre), por isso funciona em qualquer alojamento PHP.
Em desenvolvimento
(`php -S`) o código de entrada aparece já preenchido, porque não há email. Corra o servidor de desenvolvimento com um só processo:
o SQLite numa pasta do Windows acedida pelo WSL não bloqueia bem entre processos.

## Arrancar localmente

```bash
cp config.sample.php config.php   # e mudar setup_key
```

```bash
php -S localhost:8080 index.php
```

Abrir http://localhost:8080/admin → a primeira vez pede a `setup_key` do `config.php` para criar o administrador.
A base de dados é criada sozinha em `data/site.sqlite`, já com o conteúdo de `app/seed.php`.

## Publicar (cPanel / Apache)

O código vem do GitHub; o servidor só guarda o que não está no git: `config.php`, `data/` e `uploads/`.

1. **Clonar** o repositório no servidor (cPanel → *Git Version Control*, ou `git clone` no terminal) e apontar
   a raiz do domínio para essa pasta. O botão "Atualizar" só funciona se a pasta for um clone git com o remoto `origin`.
2. **Configurar:** `cp config.sample.php config.php && chmod 600 config.php` e definir
   `setup_key` e `deploy_secret` com valores longos e aleatórios (`php -r 'echo bin2hex(random_bytes(24));'`).
3. **Criar o administrador** em `https://qivolt.com/admin/setup`. Depois de criado, o setup deixa de existir.
4. **Deploy automático (opcional):** no GitHub → *Settings* → *Webhooks* → Payload URL `https://qivolt.com/git.php`,
   Content type `application/json`, Secret = `deploy_secret`, evento *push*. Sem `deploy_secret`, o `git.php` devolve 404.

O `.htaccess` bloqueia `.git`, `app/`, `data/`, `config.php` e `README.md`. Não edite ficheiros do repositório
diretamente no servidor: a atualização repõe-nos.

Os endereços do site antigo (`index.php?page=pkmt-privacy`, `…?page=pkmt_manual`) são redirecionados para os novos
(`/pkmt-privacy`, `/pkmt_manual`).

## Segurança

- Palavras-passe com `password_hash`; sessões `HttpOnly`/`SameSite`; token CSRF em todos os formulários.
- Limite de 5 tentativas / 15 min por IP no login e no setup.
- HTML do editor filtrado por lista branca (sem scripts nem iframes que não sejam YouTube).
- Uploads validados pelo conteúdo real, com nomes aleatórios e sem execução de PHP em `uploads/`.
- Imagens de partilha (`/og.png`) com URL assinado: ninguém gera imagens com texto arbitrário no domínio.
- `git.php` exige a assinatura HMAC do GitHub ou o token, comparados em tempo constante.

## SEO (automático)

| O quê | Onde |
|---|---|
| `robots.txt` | `/robots.txt` — bloqueia `/admin` e aponta para o sitemap. Desligar "Permitir indexação" nas Definições bloqueia tudo. |
| Sitemap | `/sitemap.xml` — páginas publicadas e as suas imagens, com `lastmod` |
| `llms.txt` | `/llms.txt` — resumo do site e dos serviços em Markdown, para ChatGPT, Perplexity e outros motores com IA |
| `<head>` | title, meta description, canonical, meta robots, Open Graph, verificação Google/Bing |
| JSON-LD | `Organization` (com logótipo em `/logo.png`) e `WebSite` na página inicial; `BreadcrumbList` nas outras páginas |
| Imagens de partilha | `/og.png` gera 1200×630 com o título de cada página sem capa, nas cores do tema (em cache em `data/og/`). Precisa da extensão `gd` com FreeType. |
| IndexNow | Ao guardar uma página publicada, avisa Bing/Yandex/Seznam (o Google usa o sitemap). Chave servida em `/<chave>.txt` |

Não há `feed.xml` (RSS): o site não tem artigos.
