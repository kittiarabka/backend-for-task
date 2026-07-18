# Contact Form API — тестовое задание

Backend для формы обратной связи лендинга-визитки разработчика. Чистый PHP, без фреймворка.

## 1. Как запустить

Нужен PHP 8.1+ и Composer.

```bash
composer install
cp .env.example .env
```

В `.env` заполнить `MAIL_*` (SMTP для отправки писем) и опционально `OPENAI_API_KEY`
(без ключа AI просто работает в режиме fallback, сервис не падает).

**Через MAMP** — указать document root на папку проекта, открыть `http://localhost/`.
`.htaccess` уже настроен на чистые URL (`/api/contact`, `/api/health`).

**Через встроенный сервер PHP** (без Apache, `.htaccess` не читается):
```bash
php -S localhost:8000
```
Эндпоинты тогда доступны с `.php`: `http://localhost:8000/api/contact.php`,
`http://localhost:8000/api/health.php`. Страница — `http://localhost:8000/index.html`.

## 2. Стек

- PHP 8.1+, без фреймворка — по файлу на эндпоинт в `api/`, роутинг через `.htaccess`
- Composer-пакет: `phpmailer/phpmailer` (единственная зависимость)
- AI: OpenAI API (`gpt-4o-mini`), обычный `curl`, без HTTP-клиента из composer
- `.env` читается вручную (5 строк в `functions.php`), без отдельного пакета
- Хранилище — JSON-файлы, без БД (по заданию она не обязательна)

## 3. Структура

```
api/
  contact.php     — POST /api/contact
  health.php      — GET /api/health
includes/
  functions.php   — вся логика: .env, валидация, rate limit, AI, почта, сохранение, логи
data/
  contacts.json, ratelimit.json   — появляются при первом запросе
  .htaccess                          — запрет доступа из браузера
logs/
  app.log
  .htaccess
index.html          — лендинг с формой
style.css               — стили лендинга
.htaccess               — роутинг для Apache
```

Один файл функций вместо классов/сервисов/репозиториев — для 2 эндпоинтов и одной формы
слоистая архитектура (Controller/Service/Repository) не нужна, только добавляет файлы
и непрямые вызовы. Каждый `api/*.php` — это просто последовательность:
запрос → rate limit → валидация → AI → сохранение → письма → ответ.

## 4. API

### POST /api/contact

```json
{ "name": "Иван Иванов", "phone": "+7 900 123-45-67", "email": "ivan@example.com", "comment": "Хочу обсудить проект" }
```

Ответ 201:
```json
{
  "success": true,
  "message": "Обращение принято",
  "data": {
    "id": "contact_...",
    "email_owner_sent": true,
    "email_user_sent": true,
    "ai": { "ai_used": true, "sentiment": "neutral" }
  }
}
```

Ответ 422 (валидация):
```json
{ "success": false, "message": "Ошибка валидации", "errors": { "email": "Некорректный email" } }
```

Ответ 429 — превышен лимит (по умолчанию 5 запросов / 60 сек с одного IP, см. `.env`).

### GET /api/health
Статус: доступна ли запись в `data/`, настроен ли AI, настроена ли почта.

```bash
curl -X POST http://localhost/api/contact -H "Content-Type: application/json" \
  -d '{"name":"Иван","phone":"+79001234567","email":"ivan@example.com","comment":"Тест"}'

curl http://localhost/api/health
```

### Валидация и ошибки
- `name` 2–100 символов, `phone` — regex формата, `email` — `filter_var`, `comment` — до 2000 символов
- Все строки идут через `htmlspecialchars` перед сохранением/письмом (XSS)
- Все ответы — с корректным HTTP-статусом, всё логируется в `logs/app.log`
- `set_exception_handler` в `functions.php` ловит необработанные исключения — наружу не
  улетает PHP stack trace, только JSON 500

## 5. AI-интеграция

`analyze_sentiment()` в `includes/functions.php` отправляет комментарий в OpenAI
(`gpt-4o-mini`, обычный `curl`) с промптом:

```
Определи тональность сообщения с формы обратной связи. Ответь одним словом: positive, neutral или negative.
```

Результат (`positive` / `neutral` / `negative`) сохраняется вместе с заявкой и попадает
в письмо владельцу — чтобы сразу было видно, разгневанный это клиент или нет.


## 6. Что сделано с помощью AI

Отработана структура кода и readme с помощью cloud code, исправлены мои ошибки. AI сгенерировал каркас функций, curl-запрос к OpenAI, rate limiter;
ручками вносились правки и удалялись лишние абстракции. Проверяла всё вручную.

## 7. Хранение данных

Без БД — файлов достаточно для формы на 4 поля.

- **Логи** (`logs/app.log`) — `file_put_contents(FILE_APPEND | LOCK_EX)`
- **Rate limit** (`data/ratelimit.json`) — на IP хранится `{count, start}` за текущее окно,
  запись через `LOCK_EX`. Это самый простой вариант без блокировки на чтение — для формы
  на сайте-визитке этого достаточно, при реальной нагрузке взял бы Redis
- **Заявки** (`data/contacts.json`) — все принятые заявки с результатом AI и IP
- `data/` и `logs/` закрыты `.htaccess` (`Require all denied`) от прямого доступа
