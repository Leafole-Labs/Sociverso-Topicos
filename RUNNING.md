# Como executar o Leafole Social (MVP local)

## Requisitos

- PHP 8.1+ com extensões: `pdo_sqlite`, `sqlite3`, `mbstring`, `openssl`, `json`
- Python 3.10+ (build e testes)
- OpenSSL CLI disponível no PATH (usado para assinatura Ed25519)

Verificação rápida:

```powershell
php -v
php -m
python --version
openssl version
```

## 1. Configurar o servidor Sociverso

```powershell
cd C:\Users\rafae\Downloads\Leafole-Social
Copy-Item Sociverso\config.example.php Sociverso\config.php
```

Edite `Sociverso/config.php` se precisar mudar domínio/porta. Padrão local:

- domínio: `localhost:8000`
- base URL: `http://localhost:8000`
- banco: `Sociverso/Database/sociverso.db` (criado automaticamente)

## 2. Iniciar a API do Sociverso

```powershell
cd C:\Users\rafae\Downloads\Leafole-Social
php -S localhost:8000 -t Sociverso/API/HTTP Sociverso/API/HTTP/index.php
```

Teste:

```powershell
Invoke-RestMethod http://localhost:8000/api/v1/health
Invoke-RestMethod http://localhost:8000/.well-known/sociverso
```

## 3. Acessar o Tópicos K

Em outro terminal:

```powershell
cd C:\Users\rafae\Downloads\Leafole-Social
php -S localhost:5173 -t "Tópicos K/Frontend"
```

Abra: http://localhost:5173

No campo "Servidor (API base)" use: `http://localhost:8000/api/v1`.

## 4. Acessar o Tópicos A

Em outro terminal:

```powershell
cd C:\Users\rafae\Downloads\Leafole-Social
php -S localhost:5174 -t "Tópicos A/Frontend"
```

Abra: http://localhost:5174

No campo "API base" (aba Servidor) use: `http://localhost:8000/api/v1`.

## 5. Fluxo MVP (manual)

1. Abra o Tópicos K, registre uma conta (ex.: `alice`).
2. Entre no Tópicos K.
3. Crie uma publicação pública.
4. Abra o Tópicos A, entre com a mesma conta (`alice`).
5. Veja a publicação na timeline/minhas publicações.
6. Crie um segundo usuário no Tópicos A (ex.: `bob`), siga `#alice#localhost:8000`.
7. Volte ao Tópicos K e confirme seguidores/timeline.

## 6. Build

```powershell
cd C:\Users\rafae\Downloads\Leafole-Social
python build.py topicos-k
python build.py topicos-a
python build.py all
python build.py dist
```

Saídas:

- `Tópicos K/Aplicação final/`
- `Tópicos A/Aplicação final/`
- `dist/` (distribuição completa)

## 7. Testes automatizados

Com a API rodando em `localhost:8000`:

```powershell
cd C:\Users\rafae\Downloads\Leafole-Social
python Sociverso/tests/run_tests.py
```

## 8. Federação (estado MVP)

A base de federação foi implementada (descoberta, envelope assinado Ed25519, verificação, inbox, idempotência, follow/accept básico). Para teste local entre duas instâncias é necessário rodar duas instâncias com domínios/portas diferentes e bancos separados.

Exemplo (conceitual):

```powershell
# Instância 1
$env:SOCIVERSO_INSTANCE_DOMAIN='localhost:8001'
$env:SOCIVERSO_BASE_URL='http://localhost:8001'
$env:SOCIVERSO_DB_PATH='C:\Users\rafae\Downloads\Leafole-Social\Sociverso\Database\inst1.db'
php -S localhost:8001 -t Sociverso/API/HTTP Sociverso/API/HTTP/index.php

# Instância 2 (outro terminal)
$env:SOCIVERSO_INSTANCE_DOMAIN='localhost:8002'
$env:SOCIVERSO_BASE_URL='http://localhost:8002'
$env:SOCIVERSO_DB_PATH='C:\Users\rafae\Downloads\Leafole-Social\Sociverso\Database\inst2.db'
php -S localhost:8002 -t Sociverso/API/HTTP Sociverso/API/HTTP/index.php
```

Limitação atual: a entrega remota usa descoberta HTTP para `localhost` e entrega best-effort (sem fila de retry em background). Para federação pública em produção, usar HTTPS/domínio real e completar fila/retry (pendência Q-005).

## 9. Backup / reset

- Banco: `Sociverso/Database/sociverso.db`
- Para reset local: pare o servidor e apague o arquivo `.db` (e `.db-wal`/`.db-shm` se existirem). O schema será recriado na próxima execução.
