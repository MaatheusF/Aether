/* Adiciona a data de inicio ao modelo de recorrencia -- corrige o bug onde
   o gerador de lancamentos (RecurringTemplateService::generateMissingForMonth)
   criava um lancamento em qualquer mes visitado, inclusive meses anteriores
   a criacao do modelo, porque nao existia nenhum limite inferior guardado.

   Linhas ja existentes recebem CURRENT_DATE como valor de migracao (nao tem
   como saber retroativamente qual seria o "inicio pretendido" de cada uma),
   depois o DEFAULT e removido -- toda insercao nova passa a ser obrigada a
   informar start_date explicitamente (mesmo padrao das outras colunas
   NOT NULL sem default nesta tabela, ver 003_create_schema_finance.sql). */

ALTER TABLE finance.recurring_template
    ADD COLUMN start_date DATE NOT NULL DEFAULT CURRENT_DATE;

ALTER TABLE finance.recurring_template
    ALTER COLUMN start_date DROP DEFAULT;

COMMENT ON COLUMN finance.recurring_template.start_date IS 'Primeiro dia do primeiro mes a partir do qual o gerador cria lancamentos para este modelo (sempre dia 1); meses anteriores a este nunca sao gerados, mesmo se o usuario navegar ate eles';
