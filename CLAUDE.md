# Auditoria Unimed

Sistema privado de auditoria do faturamento da clínica Núcleo Desenvolve (Laravel 13, Blade, Tailwind 4 só pelo
preflight, sqlite local / MySQL em produção). **Projeto separado da plataforma**: não lê o banco dela, só recebe
arquivos. Pergunta que responde: *o que a clínica faturou no Klingo e a Unimed não registrou, e portanto não paga?*

O layout segue o modelo de referência (lateral verde-petróleo, cartões brancos), com a marca "Auditoria Unimed" e a
logo em `public/images/logo.png` (recortada de um `.webp`; sem o arquivo o layout desenha o nome em texto): quatro etapas em abas. **Existem a 1 (conferência de faturamento), a 2
(demonstrativo, glosas) e a 3 (conferência de pagamentos: os recursos de glosa que a Unimed pagou, ligados à glosa original); o recurso em si, a contestação guia a guia
da etapa 2, ainda não**. A 4 (consolidado) é tela "ainda não construída", sem dado inventado.

## Os dois arquivos

| | Klingo (Arquivo A) | Rastreabilidade (Arquivo B) |
|---|---|---|
| Formato | tabela HTML com extensão `.xls`, UTF-8; ou CSV com vírgula em que **cada célula vem como `="texto"`** (fórmula de texto do Excel: `LeitorTabular` tira o invólucro, sem isso toda data era lida como inválida); também lê TSV | CSV `;` Windows-1252, um por dia (retrato 18h20) |
| Linha | atendimento (`ID Atend`) com `Qtd` de sessões | guia |
| Nomes | completos | **truncados** (paciente ~24, profissional ~20 caracteres) |
| Guia/carteira | **não tem** (e `Cod Tuss` vem vazio) | tem |
| Valor | tem (R$ 60 ABA clínica; R$ 68 escolar, domiciliar, psicomotricidade, psicopedagogia) | não tem |
| Unidade | nome ("NUCLEO DESENVOLVE – MOSSORÓ") | código do prestador (38000104 Mossoró, 21000430 Natal) |

A rastreabilidade diz o que a Unimed **registrou**, não o que **pagou**. Pagamento só aparece no demonstrativo
(a etapa 2 lê o que foi liberado no ciclo; a etapa 3 lê os recursos pagos, que só existem no PDF dele). A rastreabilidade é a ponte: ao casar uma linha do Klingo com uma guia, o
atendimento herda a guia, que leva ao demonstrativo.

`.xlsx`, `.xls` binário e PDF são recusados com mensagem (use o CSV do pipeline).

## Leitura do PDF do demonstrativo (02/12/2026)

Pedido do Bernardo («ler PDF» antes de publicar): a gerência envia o PDF direto, sem Python. `Pdf\TextoDePdf` lê o texto
posicionado em PHP puro (JasperReports + OpenPDF: xref clássico, FlateDecode, WinAnsi, uma célula por comando; o resto é
recusado) e `Pdf\PdfDemonstrativo` monta as seções e **só devolve o que bater ao centavo** com o cabeçalho de cada seção,
as linhas `Total(N)` e a linha «Total» do RESUMO. `LeitorDemonstrativo` entrega o PDF nas mesmas colunas do `.xls`.

- **Etapa 2:** PDF importa o demonstrativo e, se houver a seção «PG RECURSO DE GLOSAS», os recursos junto. **Etapa 3:** o PDF
  importa só os recursos; sem a seção, apenas avisa (`SemRecursos`).
- **O PDF não traz profissional, carteira nem lote**, e às vezes não imprime um dos motivos (CM122, uma vez 2510). A tela
  avisa; importar o `.xls` depois grava uma versão nova «completada» (mesmos valores, com o profissional). O PDF depois do
  `.xls` é reconhecido como já importado.
- **Medido nos 15 PDFs reais disponíveis** (02 a 10/2026, duas unidades): todas as linhas iguais às do `.xls`, na mesma
  ordem, nenhum nome diferente; hash de conteúdo idêntico ao do `.xls` em 4 competências nas duas ordens; recursos idênticos
  aos do extrator Python nos 5 meses que têm a seção; 12 a 48 MB e menos de 1,5 s.
- **Mossoró também tem recursos** (02/2026 com 251 itens e 06/2026 com 60): o que a seção «Etapa 3» diz abaixo sobre só Natal
  valia para setembro. Natal também tem em 04/2026 (80) e 07/2026 (14).
- O extrator Python (`tools/recursos/`) deixou de ser necessário; ficou como segunda leitura.
- Testes: `PdfDemonstrativoTest` com PDFs montados por `tests/Support/PdfDeTeste.php` (nomes inventados).

## Revisão antes da produção (02/12/2026)

Passo a passo da publicação em `DEPLOY.md`. **Exige PHP 8.4.1+.** O que a revisão achou e foi corrigido:

- **Etapa 2 dava erro 500 no MySQL** (`GROUP BY` com subselect, recusado por `ONLY_FULL_GROUP_BY`): o SQLite dos testes
  aceita. Rodar a suíte também em MySQL antes de publicar consulta nova; os testes assumem ids a partir de 1, então a
  rodada em MySQL precisa trocar `RefreshDatabase` por `DatabaseMigrations`.
- **Conferência lenta** (28 s na Natal): `Nomes` normalizava os mesmos nomes milhões de vezes. Com cache em memória, 2,8 s,
  e o resultado do motor é idêntico (mesma assinatura das 4.697 linhas reais).
- **Competência além do calendário caía no mês de calendário** (21/11/2026 em diante ia para a competência errada): sem
  calendário agora vale a regra 21/(M-2) a 20/(M-1), marcada como `calendario = false`. Substitui o que a seção
  «Competência e período» diz sobre o mês inteiro.
- **Executar a conferência religa o demonstrativo** da mesma unidade e competência.
- **Vários arquivos por envio** (Klingo, demonstrativo, recursos). O PHP descarta em silêncio o que passa de
  `max_file_uploads`: `app.js` bloqueia o envio e explica (limites em `LimiteDeEnvio`); acima de `post_max_size`, resposta
  413 em português. PDF passou a ser lido (seção acima).
- Cabeçalhos de segurança (`CabecalhosDeSeguranca`), Symfony 8.1 atualizado (5 avisos de segurança).
- **Havia nomes reais de pacientes em testes, comentários e neste arquivo**: trocados por nomes inventados. A primeira
  troca ficou incompleta (só procurava pares de nome do banco local): em 02/12 saíram também primeiros nomes soltos,
  sobrenomes e guias/contas reais dos testes do extrator. Antes de publicar, varrer **palavra e número** contra o banco
  e o consolidado. Nunca usar
  nome real em código, teste ou documentação.

## Competência e período (01/12/2026)

**A competência não é o mês de calendário.** Pelo calendário oficial de produção médica da Unimed, a competência M reúne os
atendimentos de 21/(M−2) a 20/(M−1) (janela de «digitação de contas pelo portal» e «importação XML/TISS»): **setembro/2026 =
21/07 a 20/08, paga em 02/11**. O envio automático e o complemento de guia são outra janela (11/(M−1) a 10/M) e não definem o
período. O pagamento é no dia 02 do mês M+2. `ReferenciaSeeder` cadastra as 12 competências de 2026 (48 janelas em
`janelas_faturamento`, geradas pela regra e conferidas contra o documento da Unimed em `PeriodoDaCompetenciaTest`; roda de
novo sem duplicar). `PeriodoDaCompetencia::de('2026-09')` devolve início, fim e pagamento; `competenciaDe('2026-08-20')`
devolve a competência de um dia. **Sem calendário para a competência, vale o mês inteiro** (comportamento antigo).

Onde vale: a conferência da etapa 1 (`ExecutorDeConferencia`, filtro do Klingo e da rastreabilidade pelo período; a tela mostra
«Período dos atendimentos» e o pagamento previsto), o seletor de competência (o padrão vem do último arquivo do Klingo) e a
etapa 3, onde a **mesma competência** vale para a conferência diária e para o demonstrativo. A lista de rastreabilidade da
etapa 1 oferece os arquivos do período **e dos 5 dias seguintes**, porque a Unimed registra com atraso. O pagamento previsto é a
data do calendário: **não comprova recebimento**. Conferências antigas por mês de calendário foram refeitas: no banco de dev as
de 20/10 viraram competência 11/2026 (21/09 a 20/10).

## Cruzamento (`MotorDeCruzamento`, puro, sem banco)

Por dia, relaxando UM critério por vez: (1) paciente+procedimento+profissional+quantidade → `confirmado`;
(2) guias fracionadas (3 sessões no Klingo = 2+1 na Unimed, mesma soma) → `confirmado`; (3) sem o profissional →
`profissional_diferente`; (4) sem a quantidade → `qtd_diverge`; (5) sem o procedimento → `procedimento_diferente`.
Sobra do Klingo: `nao_registrado`, `pendente` ou `sem_arquivo`. Sobra da Unimed: `sem_klingo`.

- **Nome** (`Nomes`): todas as palavras do nome truncado têm de estar no completo, ignorando DE/DO/DA/DOS/DAS/E; a
  última palavra pode estar cortada ao meio; uma letra trocada (ELOIZA × ELOISA) e o nome do meio
  abreviado numa inicial pelo Klingo ("PESSOA MODELO **A** TESTE" × "AMOSTRA"; cada inicial serve a uma palavra
  só) casam como *aproximado*, e a tela diz qual nome diverge. Sem a regra da inicial, cada sessão de dois
  pacientes virava duas ocorrências falsas (não registrado + só na Unimed): 36 casos nos dados reais. Das
  aproximações, ~150 são de **profissional** (Klingo e Unimed grafam o mesmo
  nome de jeitos diferentes), um problema de cadastro da clínica, não do cruzamento.
- **Cobertura = união dos períodos exportados do Klingo**, não o intervalo do primeiro ao último dia. Com exports
  não contíguos (13/05 e 25/05) os dias do meio não têm Klingo e as guias deles não entram; sem isso saíam 2.705
  "só na Unimed" falsas.
- **Determinismo**: o motor ordena as linhas do dia por chave fixa e desempata guias pela menor. Antes, duas guias
  iguais do mesmo paciente/dia trocavam de lugar conforme a ordem do arquivo (5 de 33 execuções embaralhadas).
- **Guia duplicada**: guia da Unimed sem Klingo, mas com o mesmo paciente, procedimento e profissional já pareados a
  outra guia no dia, leva o motivo "possível guia duplicada" (2 casos em 3.327).
- **Ambiguidade nunca é decidida**: nome truncado que serve a dois pacientes (PESSOA DOS TESTES ALFA × PESSOA DOS TESTES BETA) vira
  `indeterminado`. É o mesmo erro que o import de Terapias Realizadas da plataforma já cometeu.
- **Procedimento** = classe comum (`Classe`), traduzida por `procedimento_mapa`: Klingo pelo texto, Unimed pelo
  **código** (a etiqueta de texto do pipeline às vezes degenera em "ABA"). Fora do mapa vira `DESC:<chave>`, nunca
  casa e a conferência avisa.
- **Prazo de espera** (padrão 3 dias): a Unimed registra com atraso. Sobra do Klingo no dia D é `pendente` se a
  rastreabilidade mais recente importada for anterior a D+prazo, `nao_registrado` depois disso, e `sem_arquivo`
  (não conclui) se não há rastreabilidade do dia. **A "última rastreabilidade" olha arquivos posteriores ao período
  do Klingo** (primeira versão recortava o período e nunca vencia o prazo; pego por teste).
- **Valores**: `valor_diferenca` positivo = a clínica faturou mais que a Unimed registrou (risco). Guia só da Unimed
  é estimada pela mediana do preço da classe no próprio Klingo (nulo se não há Klingo da classe).
- **Sessão muito curta** (`ExecutorDeConferencia::FRACAO_TEMPO_MINIMA = 0,5`): duração menor que a metade de
  sessões × 60 min (ABA e Denver) ou × 40 (demais), ou sem check-out válido (etiqueta própria). **A regra "esperado −
  10 min" foi trocada por evidência**: contra o demonstrativo de jan–ago/2026 (19.531 guias), as 208 glosas CM107
  (tempo de execução insuficiente) têm todas duração ≤ 2,5% do esperado (sessões de ~1 minuto); a regra antiga pegava
  as 208 mas errava 4.649 guias (precisão 4%). Com 50% pega as mesmas 208 e só 56 sessões curtas sem glosa
  (precisão 79%). As 212 guias sem check-out não tiveram CM107 (68 tiveram glosa por outro motivo).
- **Classes** (`Classe`, mapa em `procedimento_mapa`): ABA clínica/escolar/domiciliar, Denver clínica/domiciliar,
  psicomotricidade, psicopedagogia, fonoaudiologia. Código ↔ etiqueta da guia é 1 a 1 nos dados (conferido em 3.340
  guias). Minutos medidos por sessão: ABA ~56, Denver ~55–62, demais ~33.
- **Operadora**: o Klingo de Mossoró grava "Unimed" e o de Natal "UNIMED NATAL"; `operadoras.klingo_nome` aceita
  vários nomes separados por `;`. Com um nome só, Natal inteira era descartada como "outra operadora".

## Conferência das contas (toda execução)

`ConferenciaDeContas` roda com os mesmos arrays que o motor recebeu e prova: cada atendimento do Klingo aparece em
exatamente um item; sessões e valor do Klingo somam igual antes e depois; cada guia da Unimed do período aparece em
algum item; sessões da Unimed somam igual (as de nome ambíguo entram pelas guias candidatas). O resultado fica em
`resumo.contas` / `contas_ok` e a tela mostra aberto e em vermelho se algo não bater. **Prova que nada se perdeu, não
que cada pareamento está certo.**

## Validação de confiabilidade (18/11/2026)

Medida em banco e armazenamento descartáveis com 15 exports reais do Klingo (nov/2025 a out/2026, Mossoró e Natal)
× rastreabilidade do Drive, usando como gabarito independente o nome completo que a Unimed registra por guia
(`guias_nao_apresentadas`, 99,9% de cobertura) e o demonstrativo (CM107). 11 conferências, 5.131 linhas, 9.886 sessões:

| Teste | Resultado |
|---|---|
| Conferência das contas | 0 falhas em 11 |
| Guias pareadas × nome completo da Unimed | 3.327: 3.102 iguais, 94 compatíveis, 129 grafia/inicial, **0 pessoa diferente** |
| Um paciente do Klingo = uma pessoa (carteira + nascimento) | 320 pacientes: 1 exceção, que é a mesma pessoa trocando de carteira em 03/03/2026; um par de gêmeos com carteira e nascimento iguais aparece como um nome só por pessoa |
| Resultado com as linhas embaralhadas | 0 de 33 execuções diferentes |
| "Não registrado" × guias solicitadas no mesmo dia | 310: **307 (99%) guia solicitada e nunca registrada pela Unimed**, 2 pacientes com mais linhas que guias, 1 caso ABA × fono (o motor deixa em duas linhas) |
| Sessão muito curta × glosa CM107 | 208 de 208 pegas, 56 falsos alarmes (ver acima) |

**O que NÃO é 100%**: (1) dias sem rastreabilidade no Drive (jan–fev/2026 Mossoró, nov/2025 Natal) viram `sem_arquivo`,
1.489 linhas (29%) sem conclusão, por desenho; (2) o gabarito não valida profissional, procedimento nem quantidade
de cada par, só o paciente (procedimento foi conferido pelo 1 a 1 código × etiqueta); (3) dos 129 pareamentos por
grafia/inicial, o comparador do teste usa a mesma tolerância do motor, então a independência é parcial (a checagem de
carteira + nascimento cobre isso); (4) 150 pares de nome de profissional divergem entre Klingo e Unimed; (5) o limiar
de 50% do tempo vem de uma amostra (jan–ago/2026), não de regra publicada da Unimed.

Para repetir com dados novos (a cada mês, ou ao receber um export do Klingo):

```
php -d memory_limit=3072M tools/validacao/avaliar.php <pasta com os data (N).xls> ["H:/Meu Drive/processed"]
php tools/validacao/tempo-cm107.php ["H:/Meu Drive/processed"]     # depois do avaliar.php
```

`avaliar.php` cria um banco em `sys_get_temp_dir()/auditoria-validacao` (nunca toca o de desenvolvimento), importa
tudo, executa uma conferência por unidade e mês e imprime o resumo acima; `nao-registrado.php` é incluído por ele.
Apagar `sys_get_temp_dir()/auditoria-validacao` depois: o banco contém nomes de pacientes.

## Importação e versões

Arquivo original guardado em `storage/app/private/auditoria/originais/{tipo}/{sha256}.ext` (disco privado, nunca
servido). Mesmo conteúdo reimportado reaproveita a importação. **A unidade vem de dentro do arquivo**, nunca de uma
escolha na tela (evita arquivo de Natal tratado como Mossoró). Cada execução grava uma `conferencias` nova com os
ids dos arquivos usados; versões anteriores e originais ficam intactos. Entre versões do Klingo vale o `ID Atend`
da mais recente; entre arquivos de rastreabilidade, a guia da mais recente.

## Etapa 2: demonstrativo da Unimed (19/11/2026)

Pergunta que responde: *do que foi apresentado à Unimed, quanto ela glosou (e por quê) e quanto liberou, e isso bate com
o Klingo?* Fica em `/auditoria-glosas` (`GlosasController`), aberta a admin e gerência. **Ainda não faz**: o recurso em
si (prazo, lote, valor recursado, decisão por guia). O que a Unimed **pagou** de recurso é a etapa 3 (seção abaixo).
Hoje a tela **mostra** a glosa, o motivo, a avaliação que a gerência deu ao motivo e o que a etapa 1 já sabia da guia.

**Quem avalia é a gerência (decisão do Bernardo, 19/11/2026):** ele só leva os dados e mantém o sistema; decidir o que
cabe recurso é da gestão. Por isso o sistema **não traz regra pronta**: `glosa_motivos` (`GlosaMotivo`) tem um registro
por código de glosa visto em qualquer demonstrativo (`CatalogoDeMotivos::sincronizar()`, chamado ao importar e ao abrir
a tela), com código e descrição do demonstrativo e três campos da gerência que nascem em branco, «a avaliar»:
`cabe_recurso` (sim / não, é perda / depende do caso), `causa` mais comum (profissional, biometria, Unimed, cadastro,
como a clínica apresentou, outra) e `orientacao` (texto: como evitar, o que anexar). A tela `/auditoria-glosas/motivos`
(`GlosaMotivosController`) lista do código mais caro ao mais barato, um formulário por código, e guarda quem salvou e
quando; voltar tudo para «a avaliar» apaga a decisão. A sincronização escreve só código e descrição (vale a grafia com
menos «?») e **nunca toca na avaliação**. Admin e gerência editam (as rotas são as de sempre, abertas aos dois papéis).
A etapa 2 mostra a avaliação ao lado de cada motivo e a tela de motivos conta quantos códigos e quantos reais em glosa
ainda estão «a avaliar». É a regra **padrão do código**: a decisão do caso concreto (guia a guia, com prazo) é do
recurso, que ainda não existe. Nos dados reais o peso é desigual: em jun/2026 o CM100 (biometria) foi R$ 14.244 dos R$
16.206 glosados em Mossoró.

**O arquivo** (`Comp;Prestador;Dt item;Item;Conta;Guia;Carteira;Lote;Qt item;Taxa;Vl apresentado;Vl liberado;Vl glosa;
Prorata;...;Nome;...;Medico;...;Glosas`). Duas formas, detectadas pelo cabeçalho: o `.xls` original da Unimed (TSV em
Windows-1252, data `dd/mm/aaaa`, competência `mm/aaaa`, um prestador e um mês) e o CSV consolidado do pipeline do Drive
(`;`, ISO, vários prestadores e meses; 106 mil linhas, 38 MB). A **competência fecha no dia 20**: a de 09/2026 reúne
atendimentos de 21/07 a 20/08, então não coincide com o mês do calendário da etapa 1. `Qt item` é a quantidade
**liberada** (zera quando a glosa é total): não serve para contar sessões apresentadas (use a rastreabilidade).
`Glosas` traz vários motivos separados por vírgula, e a descrição também tem vírgula; `MotivosDeGlosa` só corta antes
de um novo código (mesma regra da plataforma). Motivo sem acento ("Cobran?a") é degradação do pipeline: vale a grafia
com menos "?".

**Remessa e versões.** Uma `demonstrativo_remessas` por prestador (→ unidade pelo código) e competência. Conteúdo igual
a uma remessa existente é reconhecido e pulado (`ja_importada`); conteúdo diferente da mesma unidade e competência
(a Unimed reemitiu) vira a **versão seguinte e passa a ser a vigente**, com aviso; a anterior fica. O hash é do
**conteúdo numérico** (guia, item, conta, data, quantidade, três valores em centavos), não do arquivo nem dos textos:
o mesmo demonstrativo em `.xls` e em CSV é a mesma remessa. O original fica em
`storage/app/private/auditoria/originais/demonstrativo/{sha}.ext`.

**Importação** (`ImportadorDeDemonstrativo`, duas passadas em fluxo, `LeitorDemonstrativo`): a 1ª resume cada remessa
(contagem, centavos, hash) sem guardar linhas; a 2ª grava só as novas, em blocos de 200, ligando cada guia à etapa 1 já
ao gravar. Memória constante: o consolidado inteiro (106.053 linhas, 34 remessas) importa em 15–20 s com pico de
64–68 MB (sqlite local); reimportar o mesmo arquivo leva ~4–5 s e não grava nada. **Os dois parsers concordam ao
centavo:** os 17 `.xls` originais da Unimed que estavam em Downloads (TSV, Windows-1252, `dd/mm/aaaa`; 2 prestadores, 10
competências) deram `ja_importada` contra o consolidado em todos os 17. A transação **se desfaz** se o que foi gravado não bater com o
arquivo (contagem de itens, guias distintas e as três somas): demonstrativo com número errado é pior que nenhum. A
prova fica em `resumo.contas`. Encoding decidido **por linha** (o consolidado mistura UTF-8 e Windows-1252). Linha com
número de colunas errado (rodapé/RESUMO) é ignorada e contada no aviso.

**Dado sujo da Unimed, avisado e nunca corrigido**: linhas em que `apresentado − glosa ≠ liberado` (poucas por mês);
itens glosados sem motivo (32 em 106 mil); a mesma guia em mais de uma linha da remessa (`guia_repetida`: 757 linhas
em 106 mil, de 371 guias).

**Ligação por guia** (`LigacaoPorGuia`). A guia é chave **exata** (ao contrário do Klingo, que casa por nome). Cada item
vira: `completa` (guia na rastreabilidade **e** num atendimento do Klingo que a conferência da etapa 1 mais recente de
cada competência pareou), `so_rast` (a Unimed registrou, a etapa 1 não ligou a nenhum atendimento do Klingo) ou
`sem_rast` (guia fora de toda rastreabilidade importada, ou etapa 1 ainda não rodou). Do item a tela mostra duração,
tempo esperado e o alerta (mesma regra de `Tempo`, que a etapa 1 também usa). A ligação é **derivada**: «Religar com a
etapa 1» (e o import) a refazem; os valores do demonstrativo nunca mudam. Depois de importar arquivos novos ou executar
a etapa 1 para o período, religar.

**O que a ligação revelou nos dados reais** (importando o consolidado sobre 14 conferências da etapa 1, jan–ago/2026):

- **Onde o Klingo cobre o dia, a ligação é de 99,7%** (4.939 `completa` × 16 `so_rast`). O 14,6% geral é só falta de
  export do Klingo em parte dos dias, não falha da ligação.
- **Pessoa certa?** Cada item ligado foi comparado com o nome **completo** do demonstrativo (fonte independente da
  rastreabilidade, que trunca): 6.131 itens, 5.733 nome igual, 104 compatível, 293 grafia, **1 pessoa diferente** (a etapa 1
  pareou um nome truncado ao único dos dois pacientes que estava no Klingo naquele dia, e o demonstrativo mostra que a guia
  era do outro; nome truncado que é prefixo de duas pessoas). **A etapa 1 não
  tem como saber; a etapa 2 sabe.** Por isso o item ganha `pessoa_diferente` (filtro e alerta vermelho na tela). A
  validação da etapa 1 dizia "0 de 3.327": a conta com este gabarito e 6.131 itens acha 1. Limite honesto: sem nome
  completo no Klingo não há como evitar o prefixo ambíguo na etapa 1.
- **Valor do Klingo × apresentado** (por atendimento do Klingo ligado, somando todas as linhas das guias dele): 6.038
  iguais, 75 diferentes (R$ 6.152 a mais apresentado, R$ 800 a menos). A maioria é **a mesma guia em duas linhas** do
  demonstrativo (apresentado = 2× o Klingo). Pode ser duplicidade ou complemento legítimo: só mostra, não decide.
- **Os dois avisos de tempo da etapa 1 são sinais diferentes**, e a tela os separa. *Sessão curta* (com check-out) →
  CM107 (tempo de execução insuficiente): 304 de 304 glosas CM107 já avisadas, 84% dos avisos viram glosa. *Sem
  check-out* → CM100 (cobrança sem registro de biometria facial): das 135 guias sem check-out que foram glosadas, 134
  são CM100, mas 181 sem check-out foram liberadas mesmo assim (43% glosadas). Falta de check-out é o sinal de
  biometria ausente, não de tempo. (A nota antiga "212 sem check-out não tiveram CM107" é consistente: era CM100.)
- Motivos de maior valor no histórico: CM89 (guia sem execução cirúrgica), CM100, CM74 (auditoria de conta NTE), 3145
  (não autorizado por motivo técnico), CM107, CM121, 2516 (quantidade cobrada diferente da realizada), 1011
  (identificação do beneficiário não consistente).

**Repetir a validação** (banco e armazenamento descartáveis em `sys_get_temp_dir()/auditoria-validacao-glosas`, contêm
nome de paciente: apagar depois):

```
php -d memory_limit=3072M tools/validacao/glosas.php <pasta com os data (N).xls> ["H:/Meu Drive/processed"]
```

O script roda a etapa 1 (Klingo + rastreabilidade + uma conferência por unidade e mês), importa o consolidado, mede a
ligação, a pessoa certa, o valor, os dois avisos de tempo e importa os `*RELATORIO_CPLS*.xls` da pasta como
conferência cruzada de formato (esses arquivos são o demonstrativo original, não o Klingo: o script os pula na
importação do Klingo).

**Não exercitado**: o upload do consolidado (38 MB) pelo navegador na hospedagem (`upload_max_filesize`, `post_max_size`
e `max_execution_time` da Hostinger; para o histórico inteiro use o comando), religar com milhares de itens no MySQL, e
a tela com um demonstrativo reemitido de verdade (só por teste).

## Etapa 3: Conferência de Pagamentos (23/11/2026)

Pergunta que responde: *o que a Unimed liberou neste ciclo e, dos recursos de glosa que ela pagou agora, de qual glosa
cada um vem?* Fica em `/conferencia-pagamentos` (`PagamentosController`), aberta a admin e gerência. O nome «Conferência
de Pagamentos» foi mantido por pedido do Bernardo. **Não existe a data em que o dinheiro cai** em nenhum arquivo que o
sistema recebe: o demonstrativo diz o que foi liberado, não quando; a tela diz isso, e a janela de faturamento
(«pagamento previsto» de Configurações) não é usada.

**De onde vêm os dados.** O demonstrativo em **PDF** tem duas seções: «[PM] SP/SADT» (os atendimentos do ciclo, que o
`.xls` e o CSV do pipeline do Drive trazem) e, quando há, «[PM] PG RECURSO DE GLOSAS»: recursos de glosas de meses
anteriores que a Unimed pagou agora. Esta segunda **só existe no PDF**; o RESUMO do fim do PDF soma as duas. No PDF de
Natal 09/2026: 33 itens, R$ 392,00 apresentados e R$ 3.756,00 liberados; Mossoró não tinha a seção.

**O extrator** (`tools/recursos/extrair_recursos.py`, Python + pdfplumber, roda no PC, não no servidor) lê o PDF e grava
`{NAT|MOS}_RECURSOS_AAAAMM.csv` (`Comp;Prestador;Secao;Dt item;Item;Conta;Guia;Qt item;Vl apresentado;Vl liberado;Vl
glosa;Prorata;Nome`, `;`, UTF-8 com BOM, vírgula decimal). Decisões:

- **Lê pelas coordenadas das palavras, não pelo texto corrido.** A primeira análise (`pdftotext -layout`) deslocava
  `Conta` e `Beneficiário` uma linha e levou a concluir que o nome não era confiável; pelas coordenadas cada linha da
  tabela é uma linha de verdade. Conferido com a glosa original das 33 guias: **conta igual em 33/33** e **nome igual em
  32 (o 33º é o mesmo nome truncado pelo PDF)**. Os valores, datas e quantidades deram idênticos ao primeiro parser.
- **Só grava se bater, ao centavo, com o próprio PDF**: o cabeçalho da seção («N itens ... Apresentado ... Liberado ...»),
  a linha `Total(N)` e o RESUMO. Se não bater, nada é gravado e o código de saída é 2. Linha com valor e sem data, ou com
  texto fora de coluna, também é erro e não silêncio. Célula em branco vira 0,00 com aviso (não ocorreu no PDF real).
- Só lê as últimas páginas (a seção fica no fim): PDF de 167 páginas em ~1 s. PDF sem seção de recurso não gera arquivo.
  Seção desconhecida no RESUMO vira aviso.
- Testes (`tools/recursos/test_extrair_recursos.py`, 8) montam PDFs de mentira com o desenho do real e nomes inventados.
  Armadilhas: o PyMuPDF invalida o objeto de uma página quando outra é inserida (criar todas antes de escrever) e o
  pdfplumber junta palavras coladas sem espaço de verdade (cabeçalhos de duas palavras vão numa chamada só).

**Importação** (`ImportadorDeRecursos`, comando `recursos:importar`, ou o formulário da tela): mesmas regras da remessa do
demonstrativo (`recurso_remessas` + `recurso_itens`; uma remessa por prestador e competência, a unidade vem do código do
prestador, conteúdo igual é pulado, conteúdo diferente vira a versão seguinte e a anterior fica; original guardado pelo
sha em `auditoria/originais/recurso/`; contas gravado = arquivo, e a importação se desfaz se não bater). **O CSV de
recursos tem a coluna `Secao` e cada importador recusa o arquivo do outro**: os dois têm quase as mesmas colunas, e sem
essa trava o CSV de recursos entraria como «reemissão» do demonstrativo do mês e viraria a versão vigente (a mesma
`LeitorDemonstrativo`, com o parâmetro `recursos`). O PDF enviado direto é recusado com a indicação do extrator.

**O que o arquivo diz.** Em cada linha de recurso ou há valor em «Vl apresentado» ou em «Vl liberado», não nos dois:
`pago` (só liberado), `pago em parte` (os dois) e `sem liberação` (só apresentado). **O significado de «apresentado sem
liberação» é desconhecido**: negado ou ainda em análise, o arquivo não distingue. No PDF real são 3 itens (R$ 392,00); a
tela e a importação avisam e mandam confirmar com a gerência (pergunta em aberto). O **valor recorrido** é apresentado +
liberado e, nas 33 guias reais, é igual ao valor glosado na origem, ao centavo (3.756 + 392 = 4.148).

**Ligação com a glosa original** (`ConferenciaDeRecursos`): pela **guia** (chave exata), contra as glosas (`vl_glosa > 0`)
das remessas **vigentes da mesma unidade**. É **derivada e calculada ao abrir a tela, nunca gravada**, para não ficar velha
quando o demonstrativo da competência da glosa é importado depois do recurso. Uma glosa = ligada. Mais de uma: a conta
desempata, depois o valor; se nada desempata fica **ambígua e sem glosa escolhida** (mesma postura da etapa 1). Alertas:
sem glosa original, glosa ambígua, recurso maior que a glosa, pessoa diferente (nome do recurso × nome do demonstrativo da
glosa, `Nomes::mesmaPessoa`), guia repetida (nesta ou em outra competência) e, mais brandos, recurso menor que a glosa e
conta diferente. Só mostra, não decide.

**Conferência diária no topo da página (01/12/2026, pedido do Bernardo: «primeiro a conferência diária, Klingo × rastreabilidade»,
com os filtros «Só no Klingo» e «Só na rastreabilidade»).** A página abre com quatro cartões de fonte (Klingo, rastreabilidade,
demonstrativo, recursos; «Aguardando fonte» quando falta), «Diferenças entre as sessões» (sessões e registros do Klingo, da
rastreabilidade e o saldo = Klingo − rastreabilidade), cinco filtros e a tabela «Ocorrências por atendimento» (paciente,
data, profissional, procedimento, situação, qtd. Klingo, qtd. rastreabilidade, saldo), mais um «Dia a dia» recolhido. **Nada é
recalculado:** lê a conferência da etapa 1 mais recente do **mês de calendário** escolhido («Mês dos atendimentos», seletor
próprio; os pagamentos continuam pela competência do demonstrativo, que fecha no dia 20). **Atualização do mesmo dia: o seletor
«Mês dos atendimentos» saiu; a competência (por calendário, ver «Competência e período») é uma só para tudo.** Os grupos são as situações da etapa
1 reagrupadas: Só no Klingo = não registrado + pendente + sem arquivo do dia; Só na rastreabilidade = sem lançamento no
Klingo; Quantidade diferente; Revisão necessária = profissional diferente + procedimento diferente + indeterminado. Filtros
por dia, busca (paciente, profissional, guia, ID) e «Exibir nomes completos» (desligado abrevia: «PESSOA M. A. T.»). A
importação de recursos ficou como estava; o Klingo e a rastreabilidade continuam sendo importados e a conferência executada na
etapa 1. Sem conferência do mês, a seção orienta a executá-la. Testes: 4 em `PagamentosTelaTest`. Conferido no navegador com
os dados de jul–ago.

**Na tela (pagamentos).** Seletor de unidade e competência (abre na mais recente com recursos); «O que a Unimed liberou» (liberado do
demonstrativo da etapa 2 + recursos pagos = total, que deve ser o «Total» do RESUMO do PDF); quatro cartões (recorrido,
pago, sem liberação, glosa original recuperada); «De onde vêm» (por competência e motivo da glosa original, com a demora
em meses); lista com filtros (situação, só com alerta, busca por guia ou nome) e exportação em CSV.

**Validado com dado real** (Natal, 09/2026; `tools/validacao/recursos.php`, banco e armazenamento descartáveis): 33 de 33
recursos ligam a **uma** glosa (todas CM107 de 03/2026, atendimentos de jan–fev/2026, 6 meses de demora), valor igual em
33, nenhum alerta; recuperado R$ 3.756,00 de R$ 4.148,00 (90,5%); **liberado do ciclo R$ 494.160,00 + recursos R$ 3.756,00 =
R$ 497.916,00, igual ao Total do RESUMO do PDF**; reimportar o mesmo arquivo dá `ja_importada`. Tela aberta no navegador
(com e sem recurso). **Só Natal foi exercitada**: Mossoró de 09/2026 não tem a seção, então o caminho «tem recurso» de
Mossoró e os alertas com dado real (pessoa diferente, ambígua) só estão cobertos por teste.

**Ainda não**: a etapa 2 não mostra «recurso pago em ...» ao lado da glosa; o extrator não roda sozinho (o pipeline do
Drive, repositório `nucleo-desenvolve`, poderia gerar o CSV junto com os outros e dispensar o passo manual); a decisão do
recurso guia a guia (prazo, lote, recursado) continua esperando a gerência. **Deploy**: 1 migration (`php artisan migrate`);
o servidor não precisa de Python nem de pdfplumber.

## Acesso

Só login (sem registro). `php artisan auditoria:usuario {email} [--papel=admin|gerencia]` cria ou troca a senha
(mínimo 12 caracteres). Em ambiente local o `DatabaseSeeder` cria um usuário (admin) a partir de
`AUDITORIA_USER_EMAIL/PASSWORD` do `.env` (ignorado pelo git; o `.env.example` fica vazio). Sessão e cache em
**arquivo**, não no banco (lentidão vista na plataforma em hospedagem compartilhada). CSV exportado neutraliza
`= + - @` no início de texto.

**Papéis (19/11/2026)** — coluna `users.papel`, enum `App\Enums\Papel`: `admin` (acessa tudo) e `gerencia` (tudo,
menos a gestão de usuários). Não há outras permissões: a única diferença entre os dois é a tela de usuários.

- **Onde fica:** Configurações > aba "Usuários" (`/configuracoes/usuarios`, `UsuariosController`: listar, cadastrar,
  editar nome/e-mail/papel/senha, remover). Só admin vê a aba. A gerência vê Configurações sem abas.
- **Quem segura a porta é a rota:** grupo `papel:admin` (`ExigePapel`, alias em `bootstrap/app.php`), 403 para os
  demais. Não há Livewire, então toda requisição passa pelo middleware; o controller não repete a checagem. Admin
  passa em qualquer `papel:...`. A aba escondida é só conveniência.
- **Quem entra nasce gerência** (default da coluna). A migration promoveu a admin **todos os usuários que já existiam**
  (foram criados por quem administra o sistema); sem isso ninguém abriria a tela. Usuário novo pelo comando
  `auditoria:usuario` nasce **admin** (é o caminho do primeiro acesso e de recuperação); usuário já existente mantém o
  papel, a menos que `--papel` seja passado.
- **`papel` não está no `Fillable`** de propósito: sempre atribuído por código explícito (controller, comando, seeder),
  nunca por array vindo da requisição. Quem criar outro caminho de cadastro deve manter isso.
- **Ninguém muda o próprio papel nem remove a si mesmo** (tirar o admin de si trancaria a pessoa fora da tela). Não há
  trava de "último admin": com essa regra só dá para perdê-lo se dois admins se rebaixarem ao mesmo tempo; a
  recuperação é `php artisan auditoria:usuario {email} --papel=admin` no servidor.
- **Trocar a senha de alguém não derruba a sessão dele** (sessão em arquivo, sem `AuthenticateSession`); só invalida
  o cookie "lembrar de mim" (`remember_token` renovado). Remover o usuário o desloga na requisição seguinte.
- **Confirmação de remover usa `data-confirmar`** + um handler em `resources/js/app.js`, nunca `onsubmit="confirm('...')"`
  com o nome dentro: `e()` escapa aspas como entidade, o navegador as decodifica de volta e o nome "x');alert(1);('"
  viraria código. Isso já existia na remoção de janelas de faturamento (corrigido na mesma data) e passou a importar
  porque a gerência também cadastra janelas: um nome malicioso rodaria no navegador de um admin.
- Cada criação, alteração e remoção grava um `Log::info` com ids (sem senha), em `storage/logs/laravel.log`.

## Comandos

```
php artisan migrate
php artisan db:seed --class=ReferenciaSeeder     # idempotente: unidades, operadora, mapa, janelas
php artisan auditoria:usuario voce@exemplo.com   # novo = admin; --papel=gerencia para o outro papel
php artisan demonstrativo:importar <arquivo> [--competencia=AAAA-MM]   # demonstrativo da Unimed (histórico inteiro de uma vez)
python tools/recursos/extrair_recursos.py <pdf|pasta> [--saida PASTA]  # PDF do demonstrativo -> CSV dos recursos pagos (pip install pdfplumber)
php artisan recursos:importar <csv>              # CSV dos recursos pagos (etapa 3); a mesma importação da tela
npm run build                                    # obrigatório no deploy; apagar public/hot se existir
php vendor/bin/phpunit                           # 157 testes, sqlite em memória
python -m unittest discover -s tools/recursos    # 8 testes do extrator (precisa de pdfplumber e pymupdf)
```

## Armadilhas

- Blade: `Klingo@if` (diretiva colada em palavra) não compila e sobra `@endif`; em view que tem bloco
  `@php ... @endphp` nunca usar `@php(...)` de uma linha. Usar `@use(...)` para classes.
- Regra de validação em string com `|` dentro do regex é cortada: usar `preg_match` ou array de regras.
- `php artisan view:clear` depois de mudar view se o erro apontar para `storage/framework/views`.
- Blade: `vigente@endif` (palavra colada no `@endif`) também deixa sobrar `@if` sem fechar e dá `ParseError` só em
  tempo de execução; conferir buscando a regex `[A-Za-z0-9_]@(if|endif|foreach|endforeach)` em `resources/views`.
- `array_keys()` de guia numérica devolve **inteiro** (chave de array). Passado a `whereIn` numa coluna de texto, o
  MySQL converte a coluna (perde o índice e pode casar guias diferentes): `LigacaoPorGuia` faz `strval` nas guias.
- Parâmetro da URL pode vir como lista (`?motivo[]=x`): `(string) $request->query()` vira "Array to string" e dá 500.
  `GlosasController::texto()` devolve vazio nesses casos; o teste de entrada hostil pegou isto.
- PHP 8.4: `str_getcsv`/`fgetcsv` exigem o parâmetro `escape` explícito (`''`), senão cada linha emite aviso de depreciação.

## O que não foi exercitado

Upload pelo seletor de arquivo do navegador (coberto só por teste HTTP), hospedagem (Hostinger: `memory_limit`,
`upload_max_filesize`, permissão de `storage`) e leitura de XLSX (PDF só pelo extrator da etapa 3, que roda no PC, não no
servidor). O pior caso medido foi o mês de abril de
Mossoró (1.693 linhas do Klingo e ~30 arquivos de rastreabilidade) num PC local, não na hospedagem. No Windows, logo
depois de `view:clear`, dois pedidos simultâneos podem dar 500 por corrida no `rename` do cache de views: recarregar.

## Premissas a confirmar

Operadora "Unimed Natal" (nome do modelo de referência; o Klingo grava "Unimed" e "UNIMED NATAL"); janelas de setembro/2026
semeadas do modelo, não da circular da Unimed; a janela escolhida só fica registrada na conferência (nem o cruzamento
nem a etapa 3 a usam; a data em que o dinheiro cai não existe em arquivo nenhum); prazo de 3 dias é proposta; se o Klingo tiver relatório com guia ou carteira, o
casamento passa a ser exato e o por nome vira reserva. Logo: colocar em `public/images/logo.png` (o layout usa se
existir, senão desenha o nome em texto).
