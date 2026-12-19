-- Leafole Social / Sociverso
-- Schema inicial (placeholder)
--
-- Estado: fundação. Nenhuma tabela definitiva definida ainda.
-- O esquema será modelado a partir da SPEC (identidade, autenticação,
-- objetos, atividades, federação) antes da implementação do Core/API.
--
-- Convenções previstas (propostas):
-- - IDs opacos (ULID/UUID) como TEXT
-- - Timestamps em UTC (ISO 8601 ou unix epoch, a definir)
-- - Chaves estrangeiras habilitadas
-- - Migrações versionadas em ./migrations/

PRAGMA foreign_keys = ON;
