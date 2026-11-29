/* Cria o schema finance (modulo de Financas) e suas tabelas: categoria, recorrencia, parcelamento e lancamento */

CREATE SCHEMA IF NOT EXISTS finance;

CREATE TABLE IF NOT EXISTS finance.category (
    id              SERIAL PRIMARY KEY,
    user_id         BIGINT NOT NULL REFERENCES aether_core.user_user (id) ON DELETE CASCADE,
    name            VARCHAR(80) NOT NULL,
    type            VARCHAR(20) NOT NULL,
    budget_limit    NUMERIC(12, 2) NULL,
    created_at      TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at      TIMESTAMP NULL,
    CONSTRAINT uk_finance_category_user_name_type UNIQUE (user_id, name, type)
);

COMMENT ON TABLE finance.category IS 'Categoria de lancamento (renda ou despesa), customizavel por usuario';
COMMENT ON COLUMN finance.category.id IS 'Codigo sequencial da tabela';
COMMENT ON COLUMN finance.category.user_id IS 'Dono da categoria, categorias nunca sao compartilhadas entre usuarios';
COMMENT ON COLUMN finance.category.name IS 'Nome da categoria, definido pelo proprio usuario (ex: Moradia, Mercado, Salario)';
COMMENT ON COLUMN finance.category.type IS 'income ou expense, todo lancamento criado nesta categoria herda este tipo';
COMMENT ON COLUMN finance.category.budget_limit IS 'Teto mensal opcional desta categoria, NULL quando nao ha orcamento definido';
COMMENT ON COLUMN finance.category.created_at IS 'Data de criacao da categoria';
COMMENT ON COLUMN finance.category.updated_at IS 'Data da ultima edicao da categoria, NULL se nunca editada';

CREATE TABLE IF NOT EXISTS finance.recurring_template (
    id                  SERIAL PRIMARY KEY,
    user_id             BIGINT NOT NULL REFERENCES aether_core.user_user (id) ON DELETE CASCADE,
    category_id         INTEGER NOT NULL REFERENCES finance.category (id) ON DELETE RESTRICT,
    type                VARCHAR(20) NOT NULL,
    description         VARCHAR(160) NOT NULL,
    default_amount      NUMERIC(12, 2) NOT NULL,
    day_of_month        SMALLINT NOT NULL,
    active              BOOLEAN NOT NULL DEFAULT TRUE,
    is_salary_default   BOOLEAN NOT NULL DEFAULT FALSE,
    created_at          TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at          TIMESTAMP NULL
);

COMMENT ON TABLE finance.recurring_template IS 'Modelo de recorrencia, gera um lancamento novo automaticamente em cada mes';
COMMENT ON COLUMN finance.recurring_template.id IS 'Codigo sequencial da tabela';
COMMENT ON COLUMN finance.recurring_template.user_id IS 'Dono do modelo de recorrencia';
COMMENT ON COLUMN finance.recurring_template.category_id IS 'Categoria usada em todo lancamento gerado por este modelo';
COMMENT ON COLUMN finance.recurring_template.type IS 'income ou expense, deve bater com o type da categoria vinculada';
COMMENT ON COLUMN finance.recurring_template.description IS 'Descricao usada em todo lancamento gerado (ex: Aluguel, Internet, Salario)';
COMMENT ON COLUMN finance.recurring_template.default_amount IS 'Valor padrao usado ao gerar o lancamento do mes, editavel em cada lancamento gerado sem afetar este modelo nem os demais meses';
COMMENT ON COLUMN finance.recurring_template.day_of_month IS 'Dia do mes em que o lancamento gerado e datado (1-31), meses mais curtos usam o ultimo dia do mes';
COMMENT ON COLUMN finance.recurring_template.active IS 'Se false, o gerador de lancamentos para de criar novos lancamentos a partir deste modelo';
COMMENT ON COLUMN finance.recurring_template.is_salary_default IS 'Marca o unico modelo por usuario que representa o salario mensal padrao, a aplicacao garante unicidade por usuario';
COMMENT ON COLUMN finance.recurring_template.created_at IS 'Data de criacao do modelo';
COMMENT ON COLUMN finance.recurring_template.updated_at IS 'Data da ultima edicao do modelo, NULL se nunca editado';

CREATE TABLE IF NOT EXISTS finance.installment_group (
    id                   SERIAL PRIMARY KEY,
    user_id              BIGINT NOT NULL REFERENCES aether_core.user_user (id) ON DELETE CASCADE,
    description          VARCHAR(160) NOT NULL,
    total_installments   SMALLINT NOT NULL,
    created_at           TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP
);

COMMENT ON TABLE finance.installment_group IS 'Agrupa as N parcelas de uma compra parcelada';
COMMENT ON COLUMN finance.installment_group.id IS 'Codigo sequencial da tabela';
COMMENT ON COLUMN finance.installment_group.user_id IS 'Dono do grupo de parcelamento';
COMMENT ON COLUMN finance.installment_group.description IS 'Descricao da compra original (ex: Geladeira), repetida em cada parcela';
COMMENT ON COLUMN finance.installment_group.total_installments IS 'Numero total de parcelas geradas';
COMMENT ON COLUMN finance.installment_group.created_at IS 'Data em que o parcelamento foi lancado';

CREATE TABLE IF NOT EXISTS finance.entry (
    id                       SERIAL PRIMARY KEY,
    user_id                  BIGINT NOT NULL REFERENCES aether_core.user_user (id) ON DELETE CASCADE,
    category_id              INTEGER NOT NULL REFERENCES finance.category (id) ON DELETE RESTRICT,
    type                     VARCHAR(20) NOT NULL,
    description              VARCHAR(160) NOT NULL,
    amount                   NUMERIC(12, 2) NOT NULL,
    reference_date           DATE NOT NULL,
    status                   VARCHAR(20) NOT NULL DEFAULT 'planned',
    paid_at                  TIMESTAMP NULL,
    recurring_template_id    INTEGER NULL REFERENCES finance.recurring_template (id) ON DELETE SET NULL,
    installment_group_id     INTEGER NULL REFERENCES finance.installment_group (id) ON DELETE CASCADE,
    installment_number       SMALLINT NULL,
    created_at               TIMESTAMP NOT NULL DEFAULT CURRENT_TIMESTAMP,
    updated_at               TIMESTAMP NULL
);

CREATE INDEX IF NOT EXISTS idx_finance_entry_user_reference_date ON finance.entry (user_id, reference_date);

COMMENT ON TABLE finance.entry IS 'Um lancamento: renda ou despesa';
COMMENT ON COLUMN finance.entry.id IS 'Codigo sequencial da tabela';
COMMENT ON COLUMN finance.entry.user_id IS 'Dono do lancamento';
COMMENT ON COLUMN finance.entry.category_id IS 'Categoria do lancamento, define tambem seu type (herdado dela na criacao)';
COMMENT ON COLUMN finance.entry.type IS 'income ou expense';
COMMENT ON COLUMN finance.entry.description IS 'Descricao livre do lancamento';
COMMENT ON COLUMN finance.entry.amount IS 'Valor do lancamento, e um retrato gravado neste registro, nunca recalculado a partir de outra configuracao';
COMMENT ON COLUMN finance.entry.reference_date IS 'Data de competencia/vencimento, usada no filtro por mes/ano e no calculo de atraso';
COMMENT ON COLUMN finance.entry.status IS 'planned, paid ou cancelled; atrasada nao e um valor aqui, e calculado (planned com reference_date no passado)';
COMMENT ON COLUMN finance.entry.paid_at IS 'Momento em que o lancamento foi marcado como pago/recebido, NULL enquanto planned ou cancelled';
COMMENT ON COLUMN finance.entry.recurring_template_id IS 'Modelo de recorrencia que gerou este lancamento, NULL se for avulso ou parcela';
COMMENT ON COLUMN finance.entry.installment_group_id IS 'Grupo de parcelamento ao qual esta parcela pertence, NULL se nao for parcela';
COMMENT ON COLUMN finance.entry.installment_number IS 'Numero desta parcela dentro do grupo (1..total_installments), NULL se nao for parcela';
COMMENT ON COLUMN finance.entry.created_at IS 'Data de criacao do lancamento';
COMMENT ON COLUMN finance.entry.updated_at IS 'Data da ultima edicao do lancamento, NULL se nunca editado';
