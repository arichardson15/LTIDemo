# LTIDemo

LTIDemo is a language proficiency assessment platform. The development stack runs Laravel behind Nginx with MySQL and an Angular frontend.

## Development setup

Requirements: Docker with the Compose plugin, and Node.js 22/npm 10 for local frontend tests. The Angular container also uses Node.js 22.

1. Copy `.env.example` to `.env` and set non-empty local values for `MYSQL_PASSWORD` and `MYSQL_ROOT_PASSWORD`.
2. Copy `backend/.env.example` to `backend/.env`. Configure `DB_CONNECTION=mysql`, `DB_HOST=mysql`, `DB_PORT=3306`, `DB_DATABASE=ltidemo`, `DB_USERNAME=ltidemo`, and set `DB_PASSWORD` to the same value as `MYSQL_PASSWORD`. After the services start, generate an application key as your host user with `docker compose exec --user "$(id -u):$(id -g)" php php artisan key:generate`.
3. Export your host IDs so files written by the Angular container remain owned by your host user:

   ```sh
   export HOST_UID="$(id -u)"
   export HOST_GID="$(id -g)"
   docker compose up --build
   ```

The app is available at [http://localhost:4200](http://localhost:4200), Laravel at [http://localhost:8000](http://localhost:8000), and the backend health endpoint at [http://localhost:8000/api/health](http://localhost:8000/api/health). The Angular development server proxies relative `/api` requests through the internal `nginx` Compose service.

The Angular source is bind-mounted for live reload. Its `node_modules` directory uses a separate named volume; the service runs `npm ci` on startup so changes to `package-lock.json` are reflected in the persistent volume. To stop the services, run `docker compose down`.

## Tests

```sh
# Frontend
cd frontend
npm ci
npm test -- --watch=false
npm run build
cd ..

# Backend (from the repository root)
docker compose exec -T --user "$(id -u):$(id -g)" php php artisan test
```

## Laravel filesystem permissions

Laravel must be able to write to `backend/storage` and `backend/bootstrap/cache`. The PHP-FPM process runs as UID/GID `33` (`www-data`). The current development directories use the host user as owner, group `33`, group-write permissions, and the set-group-ID bit so newly created files inherit the writable group. On a fresh checkout, reproduce that setup on Linux with:

```sh
mkdir -p backend/storage backend/bootstrap/cache
sudo chgrp -R 33 backend/storage backend/bootstrap/cache
sudo chmod -R u+rwX,g+rwX backend/storage backend/bootstrap/cache
sudo find backend/storage backend/bootstrap/cache -type d -exec chmod g+s {} +
```

Run Artisan commands as your host UID/GID to avoid root-owned files in the bind mount:

```sh
docker compose exec --user "$(id -u):$(id -g)" php php artisan <command>
```

Local `.env` files and common private-key file formats are ignored by Git. Keep credentials in local environment files; only `.env.example` templates should be shared.
