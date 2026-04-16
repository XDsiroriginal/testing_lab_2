> [!IMPORTANT]
> По всем вопросам писать в тг ```@XDfurfur``` или в вк ```https://vk.com/xdsir```

# Запуск сие ии апи чуда

## Требования

- [Docker](https://www.docker.com/get-started) (версия 20.10+)
- [Docker Compose](https://docs.docker.com/compose/install/) (версия 2.0+)

## Структура папочек

```
├── Dockerfile           # Конфигурация Docker образа (PHP 8.2 + Apache + SQLite)
├── docker-compose.yml   # Оркестрация контейнеров
├── public/
│   └── index.php        # Основной файл приложения (API роутинг и логика)
├── data/
│   └── app.db           # База данных SQLite
├── uploads/             # Директория для загруженных файлов (создается автоматически)
└── .htaccess            # Правила перезаписи URL для Apache
```

## Порядок действий

### 1. Клонирование репозитория

```bash
git clone https://github.com/XDsiroriginal/testing_lab_2.git
cd testing_lab_2
```
так же можно скачать через zip или клонировать в phpStorm

### 2. Запуск через Докер

```bash
docker-compose up -d --build
```

Эта команда:
- Соберет все что нужно
- Запустит контейнер
- Хост будет доступен на ```http://localhost:8080```
- Смонтирует тома для сохранения данных (`data/`, `uploads/`, `public/`)

### 3. Проверка работоспособности

Проверьте, что контейнер запущен запущен, это можно сделать в интерфесе докера кликнув слева на ```Containers``` и там появится наш запупыш
<br>
так же можите перейти на ```http://localhost:8080```, на странице должно появится ```{"message":"Login failed"}```

### 4. Делаем автотесты

надо скачать [бруно](https://www.usebruno.com/downloads) или [постман](https://www.postman.com/downloads/). 
<br>
наш хост на который мы будем отправлять запросы ```http://localhost:8080/api-file``` 
> например ```http://localhost:8080/api-file/logout```
<br>
автотесты делаем с помощью бога и нейронок, а так же документаций. 

## Как пользваться апишкой

### Регистрация
**POST** `/api-file/registration`

```json
{
  "email": "user@example.com",
  "password": "Password123",
  "first_name": "John",
  "last_name": "Doe"
}
```

Требования к паролю: минимум 1 строчная буква, 1 заглавная буква, 1 цифра, длина от 3 символов.

### Авторизация
**POST** `/api-file/authorization`

```json
{
  "email": "user@example.com",
  "password": "Password123"
}
```

Ответ содержит токен для доступа к защищенным endpoint'ам.

### Выход
**GET** `/api-file/logout`

Требуется заголовок `Authorization: Bearer <token>`

### Загрузка файлов
**POST** `/api-file/files`

Формат: `multipart/form-data`
Параметр: `files[]` (массив файлов)

Поддерживаемые расширения: `doc`, `pdf`, `docx`, `zip`, `jpeg`, `jpg`, `png`
Максимальный размер: 2MB

### Список моих файлов
**GET** `/api-file/files/disk`

Требуется авторизация.

### Список общих файлов
**GET** `/api-file/files/shared`

Требуется авторизация. Возвращает файлы, доступные пользователю другими пользователями.

### Получение файла
**GET** `/api-file/files/{fileId}`

Скачивание файла по его ID.

### Редактирование имени файла
**PATCH** `/api-file/files/{fileId}`

```json
{
  "name": "новое_имя.pdf"
}
```

### Удаление файла
**DELETE** `/api-file/files/{fileId}`

### Управление доступами
**GET/POST/DELETE** `/api-file/files/{fileId}/accesses`

- **GET** — получить список пользователей с доступом
- **POST** — добавить доступ (передать `email` пользователя)
- **DELETE** — удалить доступ (передать `email` пользователя)

## Примеры использования

### Регистрация и загрузка файла

```bash
# Регистрация
TOKEN=$(curl -s http://localhost:8080/api-file/registration \
  -X POST \
  -H "Content-Type: application/json" \
  -d '{"email":"demo@example.com","password":"Demo123","first_name":"Demo","last_name":"User"}' \
  | jq -r '.token')

# Загрузка файла
curl -X POST http://localhost:8080/api-file/files \
  -H "Authorization: Bearer $TOKEN" \
  -F "files[]=@/path/to/your/file.pdf"
```

## Остановка сервиса

```bash
docker-compose down
```

Для полного удаления данных (включая БД и файлы):

```bash
docker-compose down -v
rm -rf data/ uploads/
```

## Логи

Просмотр логов контейнера:

```bash
docker-compose logs -f api
```

## Порты

| Порт хоста | Порт контейнера | Описание |
|------------|-----------------|----------|
| 8080       | 80              | HTTP сервер Apache |

## Технологии

- **PHP 8.2** — язык программирования
- **Apache** — веб-сервер
- **SQLite** — база данных
- **PDO** — работа с базой данных
- **Docker & Docker Compose** — контейнеризация

## Примечания

- База данных SQLite хранится в директории `data/app.db`
- Загруженные файлы сохраняются в директорию `uploads/`
- Обе директории смонтированы как volumes для сохранения данных между перезапусками
- Приложение использует JWT-подобную аутентификацию через токены в заголовке `Authorization`
