# rasuvaeff/context-db

[![Latest Stable Version](https://poser.pugx.org/rasuvaeff/context-db/v)](https://packagist.org/packages/rasuvaeff/context-db)
[![Total Downloads](https://poser.pugx.org/rasuvaeff/context-db/downloads)](https://packagist.org/packages/rasuvaeff/context-db)
[![Build](https://github.com/rasuvaeff/context-db/actions/workflows/build.yml/badge.svg)](https://github.com/rasuvaeff/context-db/actions/workflows/build.yml)
[![Static analysis](https://github.com/rasuvaeff/context-db/actions/workflows/static-analysis.yml/badge.svg)](https://github.com/rasuvaeff/context-db/actions/workflows/static-analysis.yml)
[![Psalm level](https://img.shields.io/badge/psalm-level_1-blue.svg)](https://github.com/rasuvaeff/context-db/actions/workflows/static-analysis.yml)
[![PHP](https://img.shields.io/packagist/dependency-v/rasuvaeff/context-db/php)](https://packagist.org/packages/rasuvaeff/context-db)
[![License](https://img.shields.io/badge/license-BSD--3--Clause-blue.svg)](LICENSE.md)

Превращает оставшийся бюджет [`rasuvaeff/context`](https://github.com/rasuvaeff/context)
в таймаут запроса, который соблюдает сам сервер БД, — MySQL, MariaDB и
PostgreSQL через PDO. Запрос останавливается на сервере, когда бюджет
исчерпан, а не продолжает работать после того, как вызывающий сдался.

> Пользуетесь AI-ассистентом? В [llms.txt](llms.txt) — компактный справочник по API, который можно передать модели.
> Проекты с Composer-плагином [llm/skills](https://github.com/roxblnfk/skills)
> дополнительно получают agent-скилл этого пакета в `.agents/skills/`
> автоматически при установке.

## Требования

- PHP 8.3+, `ext-pdo`
- `rasuvaeff/context` ^1.0
- `ext-pdo_mysql` для MySQL/MariaDB, `ext-pdo_pgsql` для PostgreSQL

## Установка

```bash
composer require rasuvaeff/context-db
```

## Ограничения

У PDO нет собственного таймаута на запрос (только на подключение), поэтому
пакет использует то, что даёт каждый сервер, — а даёт каждый своё:

| Сервер | На запрос (`apply()`) | На область (`within()`) | Ошибка при срабатывании |
|---|---|---|---|
| MySQL 5.7.8+ | `/*+ MAX_EXECUTION_TIME(ms) */` на главном **read-only SELECT** | `SET SESSION max_execution_time` | `HY000` / 3024 |
| MariaDB 10.1+ | `SET STATEMENT max_statement_time=s FOR …` на **любом** запросе | `SET SESSION max_statement_time` | `70100` / 1969 |
| PostgreSQL | — (синтаксиса на запрос нет) | `SET statement_timeout`, `SET LOCAL` в транзакции | `57014` |
| SQLite и прочие | без изменений | только callback | — |

- **MySQL ограничивает только read-only SELECT.** `INSERT … SELECT`,
  `UPDATE`, `DELETE` и DDL выполняются без серверного лимита, что бы вы ни
  выставили: проверяйте контекст между ними. `apply()` возвращает такие
  запросы без изменений, а не добавляет хинт, который MySQL молча проигнорирует.
- **Прерванный `SLEEP()` в MySQL возвращает 1, а не ошибку.** Настоящая работа
  падает с ошибкой 3024; не проверяйте лимит через `SELECT SLEEP(n)`.
- **PostgreSQL за pgbouncer в режиме transaction pooling**: сессионный `SET`
  достаётся тому, кто следующим получит серверное соединение. Вызывайте
  `within()` внутри транзакции или `transaction()` — тогда используется
  `SET LOCAL`, который заканчивается вместе с транзакцией.
- **Уже идущий запрос извне не отменяется.** Действует лимит, который сервер
  получил при старте запроса: отмена контекста позже его не остановит.
  `KILL QUERY` и `pg_cancel_backend()` пакет не вызывает.
- **Таймаут в PostgreSQL обрывает транзакцию.** Каждый следующий запрос падает
  с `25P02`, пока вызывающий не сделает rollback; `within()` и `run()` вашу
  транзакцию не трогают — откатывает только `transaction()`, и только свою.
- **В PostgreSQL транзакция, оставленная открытой поперёк `within()`,
  отвергается.** В PostgreSQL нет `SET` вне транзакционной семантики: если
  `within()` вызван вне транзакции, а callback открыл её и оставил открытой,
  восстановление выполняется внутри этой транзакции, и последующий rollback
  отменил бы его — в сессии остался бы бюджет. Поэтому `within()` бросает
  `LogicException`, когда callback возвращается с такой открытой транзакцией,
  и так же, когда он **бросил** исключение, оставив её открытой: тогда ошибка
  callback'а становится `previous` у `LogicException`, транзакция остаётся
  вам (`within()` её не откатывает), а после вашего rollback в сессии
  остаётся бюджет — сбросьте `statement_timeout` или выбросьте соединение.
  Безопасные формы: `transaction()` (владеет транзакцией и использует
  `SET LOCAL`), `within()` внутри вашей транзакции (тоже `SET LOCAL`) или
  транзакция, открытая и закрытая внутри callback.
- **Соединение обслуживает один Fiber за раз.** Таймаут сессии — одно
  значение на соединение: `within()` или `transaction()`, вызванный из второго
  Fiber, пока другой Fiber приостановлен внутри своей области на том же
  `\PDO`, сохранил бы временный бюджет той области как «прежний» и
  восстановил бы значения не в том порядке — оставив таймаут в сессии или
  выполняя запросы без лимита. Вместо этого он бросает `LogicException`, с
  дедлайном и без. Вложенные области в одном Fiber допустимы; каждой
  конкурентной единице работы — своё соединение.
- `within()` даёт каждому запросу бюджет, измеренный на входе, а не остаток
  после предыдущего запроса: продолжайте вызывать `assertActive()` между
  запросами.

## Использование

```php
use Rasuvaeff\Context\Context;
use Rasuvaeff\Context\Db\StatementTimeout;

[$context, $controller] = Context::background()->withTimeout(2.0);
$timeout = StatementTimeout::for($pdo);              // определяет MySQL / MariaDB / PostgreSQL

try {
    // на запрос (MySQL, MariaDB)
    $rows = $pdo->query($timeout->apply('SELECT * FROM report WHERE day = CURDATE()', $context))->fetchAll();

    // на область (все три; единственный способ в PostgreSQL)
    $rows = $timeout->within($context, static fn(): array => $pdo->query('SELECT * FROM report')->fetchAll());
} catch (\PDOException $error) {
    throw $timeout->translate($error, $context);     // ContextExpiredException, если бюджет исчерпан
} finally {
    $controller->cancel();
}
```

### `apply(string $sql, Context $context): string`

| Диалект | Результат `apply('SELECT 1', …)` при остатке 1,5 с |
|---|---|
| MySQL | `SELECT /*+ MAX_EXECUTION_TIME(1500) */ 1` |
| MariaDB | `SET STATEMENT max_statement_time=1.5 FOR SELECT 1` |
| PostgreSQL | `LogicException` — используйте `within()` |
| Unsupported | `SELECT 1` |

- MySQL: хинт ставится после **главного** SELECT — после списка CTE в
  `WITH … SELECT`, внутри ведущей скобки `(SELECT …) UNION …`, после ведущих
  комментариев. Существующий optimizer hint дополняется; существующий
  `MAX_EXECUTION_TIME` сохраняет более строгое из двух значений. Всё остальное
  (DML, версионный комментарий `/*!…*/`, SQL, который сканер не распознал)
  возвращается без изменений.
- MariaDB: в существующий список `SET STATEMENT` добавляется
  `max_statement_time`, а существующее значение сохраняет более строгое из
  двух, сравнивая и записывая его точно (`.0004` остаётся `0.0004`, а не
  округляется вверх до `0.001`).
- Двойное применение равно однократному с меньшим бюджетом.
- Без дедлайна `$sql` возвращается как есть; завершённый контекст бросает
  исключение.

### `within(Context $context, callable $callback): mixed`

Выставляет оставшийся бюджет таймаутом запроса для сессии, выполняет
callback и восстанавливает прежнее значение — и когда callback бросил (неудача
восстановления никогда не скрывает ошибку callback'а). Прежний лимит не слабее
бюджета (сравнение точное, так что `0.0004` с в MariaDB остаётся строже
бюджета в 1 мс) сохраняется: тогда ничего не выставляется и не
восстанавливается, callback выполняется после единственного чтения.

Восстановление гарантировано, кроме одного случая, который вместо этого
отвергается: в PostgreSQL, если `within()` вызван вне транзакции, а callback
вернулся **или бросил** исключение с открытой им транзакцией, `within()`
бросает `LogicException` — с дедлайном и без, чтобы это ловили и тесты без
дедлайна. Восстановление не переживёт rollback этой транзакции (см.
«Ограничения»). Брошенная callback'ом ошибка становится `previous` у
`LogicException` (`translate()` по-прежнему находит в ней серверный таймаут);
транзакция не откатывается, а после вашего rollback `statement_timeout` сессии
уже не тот, что был: сбросьте его или выбросьте соединение.

Вход, пока другой Fiber держит открытую область `within()`/`transaction()` на
том же соединении, бросает `LogicException` (см. «Ограничения»); вложенность в
одном Fiber допустима.

### `transaction(Context $context, callable $callback): mixed`

Открывает транзакцию через PDO, выполняет callback под бюджетом так же, как
`within()`, делает commit, когда callback вернулся, и rollback (с повторным
выбросом), когда бросил. В PostgreSQL лимит — `SET LOCAL`, который
заканчивается вместе с транзакцией и при commit, и при rollback — в том числе
после того, как таймаут её оборвал, — поэтому в сессии ничего не остаётся.
Сессионные переменные MySQL и MariaDB не транзакционны: там лимит
выставляется и восстанавливается вокруг callback.

```php
$id = $timeout->transaction($context, static function () use ($pdo): int {
    $pdo->exec("INSERT INTO report (day) VALUES (CURRENT_DATE)");

    return (int) $pdo->lastInsertId();
});
```

- Уже открытая транзакция — `LogicException`: вызывайте внутри неё `within()`.
- Callback не должен сам делать commit, rollback или открывать транзакцию.
- Работает с `\PDO` напрямую. Со слоем, который сам считает транзакции
  (yiisoft/db), вызывайте `within()`/`run()` внутри транзакции этого слоя.

### `run(string $sql, Context $context, callable $execute): mixed`

Не зависит от диалекта: `$execute` получает SQL для отправки. MySQL и MariaDB
получают лимит на запрос от `apply()`, на PostgreSQL `$execute` выполняется
внутри `within()` (и поэтому транзакция, оставленная `$execute` открытой,
отвергается), для неподдерживаемого диалекта `$sql` не меняется.
Возвращает то, что вернул `$execute`; завершённый контекст бросает до вызова
`$execute`.

```php
$rows = $timeout->run($sql, $context, static fn(string $sql): array => $pdo->query($sql)->fetchAll());
```

### `translate(\Throwable $error, Context $context): \Throwable`

Возвращает `ContextExpiredException` (`$error` — `previous`), если ошибка —
или `PDOException` в её цепочке `previous` — это серверный таймаут запроса, а дедлайн контекста прошёл или до него не больше
5 мс (раньше дедлайна сервер может сработать только из-за округления бюджета
вниз до миллисекунд); любая другая ошибка — или таймаут при большем остатке бюджета, то есть
лимит, выставленный не вами, — возвращается без изменений.

### yiisoft/db

Соединения `yiisoft/db` отдают PDO и оборачивают ошибки драйвера в своё
исключение с `PDOException` в `previous`; `translate()` принимает обёртку
как есть:

```php
use Yiisoft\Db\Exception\Exception as DbException;

$timeout = StatementTimeout::for($db->getActivePdo());

try {
    $value = $timeout->run($sql, $context, static fn(string $sql): mixed => $db->createCommand($sql)->queryScalar());
} catch (DbException $error) {
    throw $timeout->translate($error, $context);   // находит PDOException в цепочке
}
```

Этот рецепт исполняет `tests/Integration/YiisoftDbIntegrationTest.php` на
MySQL, MariaDB и PostgreSQL. Для транзакции вызывайте `run()`/`within()`
внутри `$db->transaction(...)` — не `transaction()`, которая открыла бы
транзакцию в обход yiisoft/db.

### Публичный API

| Класс | Описание |
|---|---|
| `StatementTimeout` | `for(PDO, ?Dialect)`, `dialect()`, `apply()`, `within()`, `transaction()`, `run()`, `translate()` |
| `Dialect` | `MySql`, `MariaDb`, `PostgreSql`, `Unsupported` — определяется по имени драйвера, а для `mysql` — по версии сервера |

## Безопасность

`apply()` вставляет только число, которое вычислил сам, — никогда не ввод
вызывающего — и возвращает SQL, который не смог разобрать, без изменений,
поэтому не может превратить корректный запрос в другой. Пользовательские
значения, как обычно, передавайте параметрами.

**Исключение: MySQL с `sql_mode=NO_BACKSLASH_ESCAPES`.** Сканер MySQL, который
ищет главный SELECT, считает `\` в строковом литерале экранированием — это
поведение сервера по умолчанию. В режиме `NO_BACKSLASH_ESCAPES` литерал,
оканчивающийся обратной косой чертой (`'C:\'`), читается как незакрытый, и
хинт может попасть внутрь следующего строкового литерала, изменив его
значение. Не используйте `apply()` на MySQL-соединениях в этом режиме
(используйте `within()`) или не допускайте обратных косых черт в литералах,
передавая такие значения параметрами. Бюджет, пришедший из другого
процесса, должен быть уже ограничен (см. `WireCodec` в `rasuvaeff/context`).

## Примеры

Исполняемые скрипты — в [examples/](examples/).
Примеры должны выполняться без фатальных ошибок и соответствовать
задокументированному публичному API.

| Скрипт | Что показывает | Нужен сервер? |
|---|---|---|
| `rewrite.php` | Что выдаёт `apply()` для каждого диалекта | нет |
| `server.php` | Бюджет 300 мс останавливает тяжёлый запрос на живом сервере | да (`CONTEXT_DB_DSN`) |

## Разработка

PHP/Composer на хосте нет — всё через Docker-образ `composer:2`:

```bash
docker run --rm -v "$PWD":/app -w /app composer:2 composer install
docker run --rm -v "$PWD":/app -w /app composer:2 composer build
docker run --rm -v "$PWD":/app -w /app composer:2 composer cs:fix
docker run --rm -v "$PWD":/app -w /app composer:2 composer test
docker run --rm -v "$PWD":/app -w /app composer:2 composer release-check
```

Интеграционный набор на живых серверах (`CONTEXT_DB_TEST` = `mysql`,
`mariadb` или `pgsql`; `CONTEXT_DB_HOST`, `CONTEXT_DB_PORT`,
`CONTEXT_DB_NAME`, `CONTEXT_DB_PASSWORD` переопределяют значения по умолчанию
`127.0.0.1`, 3306/3307/5432, `context`, `context`):

```bash
CONTEXT_DB_TEST=mysql vendor/bin/testo --suite=Integration
```

При `CONTEXT_DB_TEST=pgsql` переменная `CONTEXT_DB_PGBOUNCER_PORT` добавляет
тесты с pgbouncer; им нужен transaction pooling и `default_pool_size = 1`.

Или через Make:

```bash
make install
make build
make cs-fix
make test
make test-coverage
make mutation
make release-check
```

`make test-coverage` и `make mutation` ставят `pcov` внутри контейнера
`composer:2`, потому что в базовом образе нет драйвера покрытия.

## Лицензия

[BSD-3-Clause](LICENSE.md)
