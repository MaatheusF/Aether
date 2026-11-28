-- Migration manual do módulo Vault (o Core não usa Doctrine/migrations
-- automáticas) -- rode isso direto no mesmo Postgres/banco já usado pelo
-- Aether (ver VaultDatabaseConfig / Postgres do Poseidon).
--
-- Nomenclatura em inglês, seguindo o padrão já usado no resto do banco
-- (ex: aether_core.user_user, poseidon.devc_device).

CREATE SCHEMA IF NOT EXISTS vault;

-- Uma linha por usuário do Aether: o material de chave do "cofre" dele.
CREATE TABLE IF NOT EXISTS vault.user_key (
    user_id         INTEGER PRIMARY KEY
                        REFERENCES aether_core.user_user (id)
                        ON DELETE CASCADE,
    salt            BYTEA NOT NULL,
    wrapped_vmk     BYTEA NOT NULL,
    vmk_nonce       BYTEA NOT NULL,
    vmk_tag         BYTEA NOT NULL,
    algo_version    SMALLINT NOT NULL DEFAULT 1,
    created_at      TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at      TIMESTAMPTZ
);

COMMENT ON TABLE vault.user_key IS
    'Material de chave da Vault de cada usuário do Aether (um "cofre" por '
    'usuário). A VMK (Vault Master Key) nunca fica em claro aqui -- só '
    'cifrada pela KEK, que é derivada da senha de login do usuário no '
    'momento do step-up auth (ver VaultCrypto em aether-web).';

COMMENT ON COLUMN vault.user_key.user_id IS
    'FK para aether_core.user_user.id -- dono deste material de chave. '
    'Também é a chave primária: um usuário tem no máximo um registro aqui.';

COMMENT ON COLUMN vault.user_key.salt IS
    'Salt (aleatório, único por usuário) usado para derivar a KEK a partir '
    'da senha de login do usuário via Argon2id.';

COMMENT ON COLUMN vault.user_key.wrapped_vmk IS
    'A VMK (Vault Master Key, 256 bits aleatórios) cifrada com a KEK via '
    'AES-256-GCM. É essa VMK -- nunca a KEK -- que cifra cada senha '
    'guardada em vault.password_entry, para que uma futura troca de senha '
    'de login só precise re-embrulhar a VMK uma vez, em vez de recifrar '
    'todas as senhas guardadas.';

COMMENT ON COLUMN vault.user_key.vmk_nonce IS
    'Nonce/IV de 12 bytes usado na cifragem AES-256-GCM da VMK. Novo a '
    'cada vez que a VMK é re-embrulhada (ex: troca de senha de login).';

COMMENT ON COLUMN vault.user_key.vmk_tag IS
    'Tag de autenticação (16 bytes) do AES-256-GCM da VMK -- garante que '
    'wrapped_vmk não foi adulterado.';

COMMENT ON COLUMN vault.user_key.algo_version IS
    'Versão do esquema de cifragem usado para a VMK (começa em 1). '
    'Permite trocar o algoritmo no futuro sem quebrar dados já gravados.';

COMMENT ON COLUMN vault.user_key.created_at IS
    'Data/hora em que este material de chave foi criado (primeiro acesso '
    'do usuário à Vault).';

COMMENT ON COLUMN vault.user_key.updated_at IS
    'Data/hora da última vez que a VMK foi re-embrulhada. NULL enquanto '
    'nunca foi atualizada.';

-- Uma linha por senha guardada.
CREATE TABLE IF NOT EXISTS vault.password_entry (
    id                  BIGSERIAL PRIMARY KEY,
    user_id             INTEGER NOT NULL
                            REFERENCES aether_core.user_user (id)
                            ON DELETE CASCADE,
    title               VARCHAR(150) NOT NULL,
    account_username    VARCHAR(255),
    account_email       VARCHAR(255),
    encrypted_password  BYTEA NOT NULL,
    password_nonce      BYTEA NOT NULL,
    password_tag        BYTEA NOT NULL,
    algo_version        SMALLINT NOT NULL DEFAULT 1,
    created_at          TIMESTAMPTZ NOT NULL DEFAULT now(),
    updated_at          TIMESTAMPTZ
);

COMMENT ON TABLE vault.password_entry IS
    'Uma senha guardada por um usuário do Aether. Título/usuário/e-mail '
    'ficam em claro de propósito (permitem busca via SQL); só a senha em '
    'si é cifrada.';

COMMENT ON COLUMN vault.password_entry.id IS
    'Identificador da entrada, usado na URL/API (ex: '
    '/api/vault/users/:user_id/entries/:id).';

COMMENT ON COLUMN vault.password_entry.user_id IS
    'FK para aether_core.user_user.id -- dono desta senha guardada. Toda '
    'query do Core é filtrada por essa coluna, então um usuário nunca '
    'enxerga nem altera a entrada de outro.';

COMMENT ON COLUMN vault.password_entry.title IS
    'Nome/identificação do serviço ou site guardado (ex: "Gmail '
    'pessoal"). Texto puro -- usado na busca.';

COMMENT ON COLUMN vault.password_entry.account_username IS
    'Usuário/login da conta no serviço guardado. Texto puro (não é '
    'segredo por si só) -- usado na busca. Pode ser NULL.';

COMMENT ON COLUMN vault.password_entry.account_email IS
    'E-mail vinculado à conta no serviço guardado. Texto puro -- usado na '
    'busca. Pode ser NULL.';

COMMENT ON COLUMN vault.password_entry.encrypted_password IS
    'A senha em si, cifrada com a VMK do usuário (vault.user_key.'
    'wrapped_vmk, já decifrada) via AES-256-GCM. Nunca gravada em claro.';

COMMENT ON COLUMN vault.password_entry.password_nonce IS
    'Nonce/IV de 12 bytes usado na cifragem AES-256-GCM desta senha. '
    'Novo a cada vez que a senha é criada ou editada.';

COMMENT ON COLUMN vault.password_entry.password_tag IS
    'Tag de autenticação (16 bytes) do AES-256-GCM desta senha -- garante '
    'que encrypted_password não foi adulterado.';

COMMENT ON COLUMN vault.password_entry.algo_version IS
    'Versão do esquema de cifragem usado para esta senha (começa em 1). '
    'Permite trocar o algoritmo no futuro sem quebrar dados já gravados.';

COMMENT ON COLUMN vault.password_entry.created_at IS
    'Data/hora em que esta senha foi adicionada à Vault.';

COMMENT ON COLUMN vault.password_entry.updated_at IS
    'Data/hora da última edição desta senha. NULL enquanto nunca foi '
    'editada.';

CREATE INDEX IF NOT EXISTS idx_vault_password_entry_user
    ON vault.password_entry (user_id);

CREATE INDEX IF NOT EXISTS idx_vault_password_entry_search
    ON vault.password_entry (user_id, title, account_username, account_email);
