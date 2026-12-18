# M0616-Nurses: Hospital Nursing Staff REST API

## Description

The goal of the project is to build a REST API with Symfony to manage the nursing staff of a hospital. It replaces manual record keeping with a centralised system that lets users create, view, update and delete nurses, and check their access through a login.

## Tech stack

- PHP >= 8.2 (Composer platform set to PHP 8.2.0)
- Symfony 7.4 (`framework-bundle`, `console`, `dotenv`, `runtime`, `validator`, `yaml`)
- Doctrine ORM 3 with Doctrine Migrations
- NelmioCorsBundle (CORS for the Angular frontend)
- MariaDB (or MySQL)

## Installation

### Requirements

- PHP 8.2 or higher, with the `ctype`, `iconv` and `pdo_mysql` extensions
- [Composer](https://getcomposer.org/)
- [MariaDB](https://mariadb.org/download/) (or MySQL) running locally
- [Symfony CLI](https://symfony.com/download) (recommended, not required)

### Clone the repository

```bash
git clone https://github.com/Gerpaes/M0616-Nurses.git
cd M0616-Nurses
```

### Install dependencies

```bash
composer install
```

### Configure the environment

The committed `.env` file only holds default values and must not be edited with
real credentials. Put your local configuration in `.env.dev.local`, which is
ignored by Git.

The project needs two variables:

- `APP_SECRET`: a random secret for the `dev` environment.
- `DATABASE_URL`: the connection to your local database.

Generate a random `APP_SECRET`:

```bash
echo "APP_SECRET=$(php -r 'echo bin2hex(random_bytes(16));')" > .env.dev.local
```

Add the database connection, replacing `user`, `password` and `serverVersion`
with your own values (check your server version with `mariadb --version`):

```bash
echo 'DATABASE_URL="mysql://user:password@127.0.0.1:3306/nurses?serverVersion=11.8.6-MariaDB&charset=utf8mb4"' >> .env.dev.local
```

If the password contains special characters (`@`, `:`, `/`, `#`, `%`, `?`), they
must be URL-encoded (for example, `@` becomes `%40`).

### Set up the database

Create the database and run the migrations:

```bash
symfony console doctrine:database:create
symfony console doctrine:migrations:migrate
```

Without the Symfony CLI:

```bash
php bin/console doctrine:database:create
php bin/console doctrine:migrations:migrate
```

The migrations create the `nurse` table, with unique indexes on `internal_id`,
`license_number`, `username` and `email`, and its optional `profile_image_url`
column.

Sample nurse data is available in `data/nurses.json`.

## Usage

### Running the API

With the Symfony CLI:

```bash
symfony serve -d
```

Without the Symfony CLI:

```bash
php -S localhost:8000 -t public
```

To list all registered routes:

```bash
symfony console debug:router
```

Without the Symfony CLI:

```bash
php bin/console debug:router
```

### Postman collection

A Postman collection with requests for the API is available in
`postman/M0616-Nurses.postman_collection.json`.

## API for the frontend

This section describes the contract between this API and the Angular frontend.
All requests and responses use JSON, and **all attribute names are camelCase**.

### CORS

The browser only lets the frontend read responses from this API because CORS is
enabled with [NelmioCorsBundle](https://github.com/nelmio/NelmioCorsBundle)
(`config/packages/nelmio_cors.yaml`).

- Allowed origin: `http://localhost:4200` (the Angular dev server). Any other
  origin gets no `Access-Control-Allow-Origin` header, so the browser blocks it.
- Allowed methods: `GET`, `POST`, `PUT`, `PATCH`, `DELETE`, `OPTIONS`.
- Allowed request headers: `Content-Type`.
- Applies to every route. Preflight (`OPTIONS`) responses are cached by the
  browser for 1 hour.

The origin is read from the `CORS_ALLOW_ORIGIN` environment variable. Its default
lives in `.env`; to change it locally, override it in `.env.local` (not committed):

```bash
CORS_ALLOW_ORIGIN=http://localhost:4300
```

Only one exact origin is supported with the current configuration
(`origin_regex: false`).

### Model: Nurse

| Attribute | Type | Required on create | In responses | Rules |
| --------- | ---- | ------------------ | ------------ | ----- |
| `id` | number | no (generated) | yes | Auto-increment |
| `internalId` | string | yes | yes | Max 20, unique, cannot be changed with `PUT` |
| `firstName` | string | yes | yes | Max 100, letters and spaces only |
| `lastName` | string | yes | yes | Max 100, letters and spaces only |
| `licenseNumber` | string | yes | yes | Max 20, unique (a number is also accepted on create and stored as a string) |
| `username` | string | yes | yes | Max 50, unique |
| `password` | string | yes | **no, never returned** | Max 255 on create; 8 to 72 characters when changed with `PUT` |
| `email` | string | yes | yes | Valid email, max 180, unique |
| `shift` | string | yes | yes | `morning`, `afternoon` or `night` |
| `profileImageUrl` | string \| null | no | yes (`null` if none) | Absolute URL with a TLD (e.g. `https://…/avatar.png`), max 255. `""` is stored as `null` |

TypeScript interface the frontend can use for responses:

```ts
export interface Nurse {
  id: number;
  internalId: string;
  firstName: string;
  lastName: string;
  licenseNumber: string;
  username: string;
  email: string;
  shift: 'morning' | 'afternoon' | 'night';
  profileImageUrl: string | null;
}
```

### Endpoints

`{id}` only accepts digits. Example nurse used below:

```json
{
  "id": 7,
  "internalId": "INT-007",
  "firstName": "Laura",
  "lastName": "Gomez",
  "licenseNumber": "LIC-007",
  "username": "lgomez",
  "email": "lgomez@example.com",
  "shift": "morning",
  "profileImageUrl": null
}
```

| Method | URL | Body example | Success response | Error codes |
| ------ | --- | ------------ | ---------------- | ----------- |
| GET | `/nurse` | — | `200` array of `Nurse` | — |
| GET | `/nurse/index` | — | `200` array of `Nurse` (same as `/nurse`) | — |
| GET | `/nurse/{id}` | — | `200` `Nurse` | `404` |
| GET | `/nurse/name/{name}` | — | `200` one `Nurse` | `404` |
| GET | `/nurse/search?name=…&shift=…` | — (query parameters, both optional) | `200` array of `Nurse` (`[]` if nothing matches) | `422` invalid `shift` |
| POST | `/nurse/new` | All fields of the model except `id` (see below) | `201` the created `Nurse` | `400` invalid JSON, `422` validation errors, `409` duplicate (concurrent requests) |
| PUT | `/nurse/{id}` | Any subset of `firstName`, `lastName`, `licenseNumber`, `username`, `password`, `email`, `shift`, `profileImageUrl`, e.g. `{"firstName": "Lucia", "shift": "night"}` | `200` the updated `Nurse` | `400` invalid or empty JSON, `404`, `422` validation errors |
| DELETE | `/nurse/{id}` | — | `200` `{"message": "Nurse deleted successfully"}` | `404` |
| POST | `/nurse/login` | `{"user": "lgomez", "password": "MyPassword123"}` | `200` `{"success": true, "message": "Login correcto", "nurse": Nurse}` | `400`, `401` |

Using any other HTTP method on an existing URL returns `405`.

`POST /nurse/new` body:

```json
{
  "internalId": "INT-007",
  "firstName": "Laura",
  "lastName": "Gomez",
  "licenseNumber": "LIC-007",
  "username": "lgomez",
  "password": "MyPassword123",
  "email": "lgomez@example.com",
  "shift": "morning",
  "profileImageUrl": "https://example.com/avatars/lgomez.png"
}
```

`profileImageUrl` is optional and can be omitted or sent as `null`.

Error response formats (they differ between endpoints, see Known issues):

| Case | Body |
| ---- | ---- |
| `404` on `GET`/`DELETE`/`/nurse/name/{name}` | `{"error": "Nurse not found"}` |
| `404` on `PUT` | `{"error": "Enfermero no encontrado"}` |
| `400` on `POST /nurse/new` | `{"error": "Invalid JSON"}` |
| `400` on `PUT` | `{"error": "Datos no válidos"}` |
| `422` on `POST /nurse/new` | `{"errors": {"email": ["This value is already used."], "shift": ["The value you selected is not a valid choice."]}}` (array of messages per field) |
| `422` on `PUT`, field validation | `{"errors": {"firstName": "El nombre solo puede contener letras y espacios"}}` (one message per field) |
| `422` on `PUT`, forbidden/unknown/non-string field | `{"error": "El ID interno no se puede modificar"}` |
| `409` on `POST /nurse/new` | `{"error": "Nurse already exists"}` |
| `422` on `GET /nurse/search` | `{"errors": {"shift": "Shift must be morning, afternoon or night"}}` |

Duplicated `internalId`, `licenseNumber`, `username` or `email` normally return
`422` with "This value is already used." on that field.

### Login

`POST /nurse/login`

- Receives `{"user": "<username>", "password": "<password>"}`. Note that the key
  is `user`, not `username`. Both are required.
- `200` → `success`, `message` and the logged-in nurse in `nurse`, in the same
  format as `GET /nurse/{id}` (never includes `password`):

  ```json
  {
    "success": true,
    "message": "Login correcto",
    "nurse": {
      "id": 7,
      "internalId": "INT-007",
      "firstName": "Laura",
      "lastName": "Gomez",
      "licenseNumber": "LIC-007",
      "username": "lgomez",
      "email": "lgomez@example.com",
      "shift": "morning"
    }
  }
  ```

- `400` (missing `user` or `password`, or invalid JSON) →
  `{"success": false, "message": "El usuario y la contraseña son obligatorios"}`
- `401` (unknown user or wrong password) →
  `{"success": false, "message": "Usuario o contraseña incorrectos"}`

The frontend keeps `nurse` (especially `nurse.id`, needed for `PUT` and
`DELETE /nurse/{id}`) as its session. There is no token: the session only exists
in the client (see Known issues: no authentication).

### Search

`GET /nurse/search` is the endpoint the frontend should use. Both query
parameters are optional and can be combined:

| Parameter | Match |
| --------- | ----- |
| `name` | Partial and case-insensitive, on `firstName`, `lastName` or the full name `"firstName lastName"`. `%` and `_` are searched as plain text. |
| `shift` | Exact: `morning`, `afternoon` or `night`. Any other value returns `422`. |

- Always returns an **array** of `Nurse`, ordered by `lastName` and then
  `firstName`. No match returns `200` with `[]` (never `404`).
- Without parameters, or with empty ones (`?name=&shift=`), it returns every nurse.
- Accents: with MariaDB/MySQL the default `utf8mb4` collations ignore them
  (`garcia` finds `García`). SQLite, used by the tests, does not.
- Examples: `/nurse/search?name=gar`, `/nurse/search?shift=night`,
  `/nurse/search?name=laura%20gomez&shift=morning`. Build the URL with
  `HttpParams` (or `encodeURIComponent`) so spaces and accents are encoded.

`GET /nurse/name/{name}` (older endpoint, kept for compatibility)

- Only one criterion: `firstName`, exact match (no partial match, no last name,
  no shift). Whether it is case-sensitive depends on the database collation
  (MySQL/MariaDB collations are usually case-insensitive).
- Returns **one** nurse object (the first match), not an array, or `404`.
- Encode the name in the URL (`encodeURIComponent`) if it contains spaces or
  accents.

### Profile image

Each nurse has an optional `profileImageUrl`:

- It is a URL to an image hosted elsewhere; the API does not store files.
- It is validated as an absolute URL with a top-level domain (`https://cdn.example.com/a.png`
  is valid, `not-a-url` or `http://localhost/a.png` return `422` on `profileImageUrl`).
  Max 255 characters.
- It can be sent on `POST /nurse/new` and changed with `PUT /nurse/{id}`. Send
  `null` (or `""`) to remove the image. Any type other than string or `null`
  returns `422`.
- Every response that contains a nurse includes `profileImageUrl`. When it is
  `null`, the frontend shows its default image.

### Known issues

- `GET /nurse` and `GET /nurse/index` are duplicated.
- Create is `POST /nurse/new` instead of the REST convention `POST /nurse`.
- `PATCH` is allowed by CORS but there is no `PATCH` route; partial updates use `PUT`.
- No authentication or authorization: any client can update or delete nurses.
- Error bodies are not consistent (`error` vs `errors`, string vs array) and some
  messages are in Spanish and others in English.
- No pagination on the list endpoints (they return every nurse).

## Sequence diagram

The diagram follows the sequence diagram of the project brief. The flow is the same with a local database (localhost) or a centralised one (server).

```mermaid
sequenceDiagram
    participant C as Browser / HTTP client
    participant N as NurseController
    participant D as Database

    Note over C,D: Login
    C->>N: POST /nurse/login
    N->>D: login(user, pw)
    D-->>N: nurse found?
    alt user and password exist
        N-->>C: JSON {success: true, nurse}
    else user or password do not exist
        N-->>C: JSON {success: false}
    end

    Note over C,D: List nurses
    C->>N: GET /nurse/index
    N->>D: getAll()
    D-->>N: List<Nurse>
    N-->>C: JSON List<Nurse>

    Note over C,D: List nurse by name
    C->>N: GET /nurse/name/{name}
    N->>D: findByName(name)
    D-->>N: Nurse
    N-->>C: JSON Nurse
```

## Tests

Functional tests live in `tests/Controller/NurseControllerTest.php`. They use a
SQLite database (`var/test.db`, configured in `.env.test`) whose schema is
created automatically, so they never touch the real database.

```bash
php bin/phpunit
```

The Postman collection creates its own test nurses, uses them for login, search,
update and delete, and deletes them at the end.

## Project structure

```
src/
  Controller/   # HTTP controllers
  Entity/       # Doctrine entities
  Repository/   # Doctrine repositories
  Kernel.php
migrations/     # Doctrine migrations
tests/
  Controller/   # Functional tests for the controllers
data/
  nurses.json   # Sample nurse data
postman/        # Postman collection
```

## Debugging

- Logs: `var/log/dev.log`
- Project overview: `symfony console about`
