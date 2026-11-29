# Módulo de Finanças — Escopo

> Status: **escopo fechado, implementação ainda não iniciada.** Este documento existe
> pra não perder o escopo entre sessões (já aconteceu uma vez) -- qualquer sessão futura
> trabalhando no Aether deve ler este arquivo antes de desenhar o schema/Core/Web deste
> módulo.

## Arquitetura: 100% Symfony, sem o Core

Diferente do Vault (que cifra dados sensíveis e por isso tem um módulo dedicado no
Core com API HTTP própria), o módulo de Finanças **não se comunica com nenhum outro
módulo** -- não há motivo pra existir uma API interna pra isso. Ele é implementado
inteiramente no `aether-web` (Symfony): Entities/Repositories Doctrine, Controllers,
Services e Twig, tudo no Web. **Não existe `FinanceController`/`FinanceService` no
Core, nem chamada HTTP Web → Core pra este módulo.**

O schema (`finance.*`) mora no mesmo Postgres que os demais módulos, mas é acessado
direto pelo Doctrine do Symfony -- as migrations deste módulo também ficam do lado do
Web (Doctrine Migrations), não em `aether-core/sql/migrations` como o Vault.

## Problema que resolve

Hoje Matheus e Luana controlam o orçamento cada um no seu canto (Luana usa um app
externo) -- nenhum dos dois consegue acompanhar o detalhe do outro. O módulo de
Finanças do Aether substitui isso por um lugar único onde cada um lança as próprias
rendas/despesas. (A visão combinada do casal é v2 -- ver "Roadmap futuro".)

## Visibilidade (multiusuário)

- **Dados próprios**: cada usuário lança e vê o próprio detalhe -- lançamento a
  lançamento, categorias, etc. Um usuário não edita o lançamento do outro.
- **Sem dashboard combinado por enquanto**: a ideia de uma tela somando os dois
  (renda total do casal, despesas totais, saldo combinado) fica pra **v2** -- ver
  "Roadmap futuro". No MVP, cada usuário só vê os próprios dados.
- **Sem acerto de contas**: ao contrário de apps tipo Splitwise, o módulo **não**
  calcula "quem deve quanto pra quem" em despesas compartilhadas da casa. É só
  registro e visão -- se um dia isso for necessário, é escopo futuro, não deste.

## Lançamentos (rendas e despesas)

Um lançamento tem:

- **tipo**: renda ou despesa
- **valor**
- **descrição**
- **categoria** (ver abaixo)
- **data de referência** (a qual mês/competência pertence -- pensado pro "salário
  real do mês", que varia mês a mês, não é um valor fixo recorrente)
- **status** (ver "Status do lançamento" abaixo)
- **recorrência** (ver abaixo)
- **parcelamento** (ver "Compra parcelada" abaixo) -- um lançamento pode ser uma das
  N parcelas de uma compra, nesse caso sabe qual compra/grupo de parcelas pertence

## Status do lançamento

Três estados guardados no lançamento (não é mais só pendente/pago):

- **Planejada**: ainda não aconteceu de fato -- é a previsão. É o status inicial de
  todo lançamento novo, inclusive os gerados automaticamente pela recorrência (ver
  abaixo) e cada parcela futura de uma compra parcelada.
- **Paga/Recebida**: o dinheiro realmente saiu (despesa) ou entrou (renda) -- cobre
  tanto "fui conferindo e marcando ao longo do mês" quanto "só confiro tudo no fim do
  mês de uma vez".
- **Cancelada**: não vai acontecer naquele período (ex: uma recorrência que esse mês
  não ocorreu), mas o usuário quer manter o registro em vez de excluir -- preserva o
  histórico (útil, por exemplo, pra não quebrar a "evolução de um item específico ao
  longo do tempo" quando um mês fica sem aquele gasto de propósito).

**Atrasada** não é um status guardado -- é calculado na hora de exibir: lançamento
com data de referência/vencimento no passado e status ainda **Planejada** aparece
sinalizado como atrasado na tela, sem precisar o usuário marcar nada.

## Categorias

**Customizáveis por usuário** -- cada um cria, edita e apaga as próprias categorias
(ex: Moradia, Mercado, Lazer, Transporte, Salário, Freela...). Não é uma lista fixa
definida pelo sistema. Dá pra ter categorias de renda e de despesa (ex: "Salário" só
faz sentido pra renda).

## Recorrência

Despesas/rendas recorrentes (aluguel, assinatura, etc.) usam um **modelo de
recorrência**: cadastra uma vez ("Aluguel, R$1800, todo dia 10") e o sistema **gera o
lançamento automaticamente em cada mês novo**, já esperando o usuário:

- conferir/ajustar o valor daquele mês (ex: conta de luz varia), e
- marcar como pago quando pagar.

Não é só uma etiqueta pra filtro -- o lançamento do mês precisa existir de verdade
sem o usuário ter que recriar manualmente todo mês.

## Configuração: salário mensal padrão

Existe uma configuração própria pro usuário definir o **salário mensal padrão**
(valor fixo que normalmente recebe). Na prática, é implementado como um caso
particular de recorrência de renda (categoria "Salário"), mas exposto numa tela de
configuração dedicada, já que é a âncora de renda da maioria dos usuários:

- Cada mês novo, o sistema já gera o lançamento de renda daquele mês usando o valor
  configurado como padrão -- **editável naquele mês** se o valor recebido de verdade
  for diferente (hora extra, desconto, 13º, etc.), exatamente como qualquer outro
  lançamento recorrente.
- **Regra crítica de histórico**: o valor usado nos cálculos de um mês é sempre o
  valor **gravado no lançamento daquele mês** (um "retrato" do momento em que foi
  gerado/editado) -- nunca um valor recalculado a partir da configuração atual.
  Assim, se o salário padrão mudar no futuro (ex: aumento), isso só afeta os
  lançamentos gerados **a partir dali em diante**; os meses anteriores continuam
  exatamente como estavam, porque já têm seu próprio valor gravado, independente do
  que a configuração diz hoje.

## Compra parcelada

Ao lançar uma compra em N vezes (ex: "Geladeira, 12x de R$150 no cartão"), o sistema
gera as N parcelas de uma vez, uma em cada mês futuro, todas linkadas ao mesmo grupo
de parcelamento (pra saber, olhando qualquer uma delas, "isso é a parcela 3 de 12" e
poder ver o conjunto inteiro). É um conceito diferente de recorrência: a recorrência
não tem fim definido (ou só termina quando o usuário cancela), o parcelamento tem um
número fixo de ocorrências decidido no momento do lançamento.

## Orçamento por categoria

Por categoria (de despesa), o usuário pode definir um teto mensal (ex: "Lazer: até
R$600/mês"). O sistema mostra quanto já foi gasto daquele teto no mês corrente e
avisa quando está perto ou passou do limite -- informação de apoio, não bloqueia o
lançamento.

## Projeção de saldo do mês

Com base no que já entrou/saiu (pago) mais o que ainda está pendente de pagar/receber
no mês corrente, mostrar uma previsão de saldo final do mês -- ajuda a saber, antes do
mês fechar, se vai sobrar ou faltar dinheiro.

## Lembrete de vencimento

Aviso (visual, na tela -- notificação push fica para quando/se o Aether tiver esse
mecanismo de forma geral) quando uma despesa pendente está perto do vencimento.

## Consulta histórica (importante -- não é só "mês atual")

O módulo precisa funcionar tão bem navegando pra trás quanto no mês corrente:

- **Filtro por mês**: navegar/filtrar a lista de lançamentos e os indicadores por
  qualquer mês anterior, não só o mês corrente.
- **Evolução de um item específico ao longo do tempo**: poder escolher um lançamento
  recorrente específico (ex: "Internet") e ver todos os seus valores/históricos mês a
  mês -- útil pra notar quando uma conta subiu de preço, por exemplo. Na prática isso
  é "filtrar todos os lançamentos gerados por aquele modelo de recorrência,
  ordenados por mês".

## Balancete (extrato de conferência)

Além dos indicadores/gráficos (que resumem), existe uma tela no estilo **balancete
contábil**: lista **todas** as entradas e **todas** as saídas do período selecionado
(mês, por padrão -- respeita o mesmo filtro de mês da consulta histórica), separadas
em duas seções/colunas, com:

- subtotal de entradas
- subtotal de saídas
- **saldo final = entradas − saídas**, explícito ao final

O objetivo é permitir *conferir* o saldo manualmente, item por item -- diferente da
lista de lançamentos (que é uma lista plana com filtro por categoria/status/
recorrência), o balancete é pensado como um extrato fechado de um período, pra
validação. É também a base natural pra exportação em PDF (ver roadmap futuro): o PDF
exportado é essencialmente este balancete impresso.

## Avaliados e descartados por ora

- **Contas/carteiras** (separar saldo por conta corrente/cartão/dinheiro) -- não
  entra agora; lançamento não pertence a uma conta específica.
- **Anexo de comprovante** (foto/PDF por lançamento) -- não entra agora.

Se a necessidade aparecer mais pra frente, revisar este documento antes de
implementar -- não foram esquecidos, foram conscientemente deixados de fora.

## Roadmap futuro (fora do MVP, mas faz parte do escopo de longo prazo)

- **Dashboard combinado do casal (v2)**: tela/indicadores somando Matheus + Luana
  (renda total, despesas totais, saldo combinado -- os mesmos indicadores mensais e
  anuais da visão individual, só que agregados), sem misturar o detalhe de quem
  lançou o quê a não ser que o usuário entre na tela individual do outro pra olhar.
  Continua **sem acerto de contas** (ver acima) quando chegar a hora de construir.
- **Exportação em PDF**: gerar um relatório em PDF do período filtrado (mês ou
  intervalo), com os indicadores e a lista de lançamentos.
- **Importação de extrato bancário + conciliação**: o usuário importa um extrato
  (ex: OFX/CSV do banco) e o sistema abre uma tela nova comparando as linhas do
  extrato com os lançamentos já existentes no sistema naquele período:
  - linhas do extrato que batem com um lançamento existente são **linkadas** a ele
    (confirma que aquele lançamento realmente aconteceu daquele jeito);
  - linhas do extrato sem lançamento correspondente viram **lançamentos novos**
    (o usuário revisa/categoriza antes de confirmar);
  - lançamentos do sistema que não aparecem no extrato ficam sinalizados pra
    revisão (pode ser um lançamento pendente que ainda não caiu, ou um erro de
    lançamento).
  Esse é o recurso mais complexo do módulo -- entra só depois do núcleo (lançamentos,
  categorias, recorrência, parcelamento, filtro histórico) estar sólido.

## Indicadores e gráficos — visão individual

**Mensal:**
- Saldo do mês (renda − despesas)
- Projeção de saldo do mês corrente (ver acima)
- Despesas por categoria (pizza ou barra), com indicação de orçamento quando a
  categoria tiver um teto definido
- Evolução renda vs. despesa nos últimos meses (linha)
- Planejada vs. paga no mês corrente (e sinalização de atrasada, ver "Status do
  lançamento")

**Anual:**
- Total de renda, total de despesa e saldo acumulado do ano (ano corrente, com opção
  de escolher outro ano -- reaproveita o mesmo filtro de período da consulta
  histórica)
- Evolução mês a mês dentro do ano (linha/barra com os 12 meses lado a lado -- saldo
  de cada mês do ano selecionado)
- Despesas por categoria somadas no ano (pizza ou barra), pra enxergar onde o dinheiro
  foi de fato ao longo do ano todo, não só num mês isolado
- Comparativo entre anos (ex: total do ano corrente vs. ano anterior), quando houver
  histórico suficiente

## Fora de escopo (definitivo, não é "depois")

- Cálculo de divisão/acerto de despesas compartilhadas (tipo Splitwise)
- Categorias fixas/pré-definidas pelo sistema (são customizáveis, ver acima)

## Próximos passos (quando retomar)

1. Desenhar o schema do banco (`finance.*`, direto no Doctrine do `aether-web` --
   sem passar pelo Core, ver "Arquitetura" acima -- nomes em inglês, todas as
   tabelas/colunas comentadas) -- já contemplando lançamento, categoria, modelo de
   recorrência (incluindo o caso particular do salário padrão), grupo de
   parcelamento e orçamento por categoria desde o desenho inicial, mesmo que a UI de
   algum desses venha depois.
2. Entities/Repositories/Services/Controllers no `aether-web`, seguindo a mesma
   organização por módulo já usada no Vault (`src/.../Finance/...`), mas sem
   equivalente nenhum no Core.
3. Telas no Web: lista de lançamentos (com filtro por mês/categoria/status/
   recorrência), balancete do período (entradas vs. saídas vs. saldo final),
   formulário de lançamento (com opção de parcelar), configuração de salário
   padrão, gestão de categorias (+ orçamento por categoria), dashboard individual
   com indicadores mensais e anuais.
4. Mais pra frente (v2): dashboard combinado do casal, exportação em PDF,
   importação de extrato + tela de conciliação.
