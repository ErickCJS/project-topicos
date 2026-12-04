# Instalación y despliegue de SGRS JLO en Render

Esta guía explica cómo publicar la aplicación web SGRS JLO en Render usando el Dockerfile que se encuentra en la raíz del repositorio y una base de datos MySQL externa.

El resultado será una aplicación web accesible mediante una URL HTTPS de Render. No es necesario instalar PHP, Composer, Node.js ni Apache directamente en Render: Docker prepara el entorno durante la construcción de la imagen.

Repositorio: [ErickCJS/project-topicos](https://github.com/ErickCJS/project-topicos)

## 1. Cómo se despliega este proyecto

El despliegue está preparado con estos componentes:

| Componente | Uso en el proyecto |
|---|---|
| Laravel 12 | Aplicación web y API |
| PHP 8.3 | Entorno de ejecución |
| MySQL | Base de datos externa |
| Docker | Construcción y ejecución del contenedor |
| Apache | Servidor web dentro del contenedor |
| Composer | Instalación de dependencias PHP |
| Node.js 22 y npm | Compilación de los estilos Tailwind CSS |
| Render Web Service | Alojamiento de la aplicación |

Archivos importantes:

- `Dockerfile`: construye la imagen en varias etapas, instala las dependencias PHP, compila los estilos y prepara Apache.
- `docker/entrypoint.sh`: configura el puerto asignado por Render, prepara los permisos y el almacenamiento, genera la caché de configuración, ejecuta migraciones cuando están habilitadas e inicia Apache.
- `.dockerignore`: evita copiar archivos innecesarios o sensibles, como `.env`, `vendor` y `node_modules`.
- `.env.example`: muestra las variables de entorno de referencia. No contiene las credenciales de producción.
- `bootstrap/app.php`: registra la ruta de comprobación de salud `/up`.

El repositorio no incluye un archivo `render.yaml`. Por eso, la creación inicial del servicio se realiza desde el panel de Render.

## 2. Requisitos previos

Antes de crear el servicio, se necesita:

1. Acceso al repositorio de GitHub.
2. Una cuenta en [Render](https://render.com/).
3. Una base de datos MySQL externa, creada y accesible desde Render.
4. Las credenciales de conexión a esa base de datos.
5. Una clave `APP_KEY` para Laravel.

### Preparar la base de datos

Crear una base de datos vacía en el proveedor MySQL elegido y guardar los siguientes datos:

- Host del servidor.
- Puerto de conexión, normalmente `3306`.
- Nombre de la base de datos.
- Usuario.
- Contraseña.
- Certificado CA, únicamente si el proveedor exige una conexión TLS/SSL.

No utilizar `localhost` como host de la base de datos: en Render, la aplicación se ejecuta dentro de un contenedor separado. Se debe introducir el host remoto entregado por el proveedor.

Si la base de datos ya contiene información, realizar un respaldo antes de desplegar o aplicar nuevas migraciones.

### Generar la clave de Laravel

En una copia local del proyecto, con las dependencias de Composer instaladas, ejecutar:

```bash
php artisan key:generate --show
```

Copiar el valor completo que muestra el comando, incluido el prefijo `base64:`. Se utilizará como valor de `APP_KEY` en Render.

La clave debe mantenerse igual entre despliegues. No generar una clave nueva al actualizar la aplicación, porque Laravel la utiliza para cifrar datos y cookies.

## 3. Crear el servicio web en Render

1. Ingresar a [Render Dashboard](https://dashboard.render.com/).
2. Seleccionar `New` y luego `Web Service`.
3. Conectar GitHub si todavía no está vinculado.
4. Seleccionar el repositorio `ErickCJS/project-topicos`.
5. Configurar el servicio con los siguientes valores:

| Campo | Valor |
|---|---|
| Name | `project-topicos-web` (o un nombre disponible) |
| Branch | `main` |
| Runtime / Language | `Docker` |
| Root Directory | Dejar vacío |
| Dockerfile Path | `./Dockerfile` |
| Docker Context | `.` (raíz del repositorio), si el panel muestra este campo |
| Health Check Path | `/up` |

El Dockerfile está en la raíz del repositorio, por lo que no se debe indicar una subcarpeta como directorio raíz.

No configurar un Build Command ni un Start Command personalizado. El Dockerfile y `docker/entrypoint.sh` ya contienen las instrucciones de construcción y arranque. Tampoco reemplazar el comando de Docker en Render.

Render utiliza `PORT=10000` de forma predeterminada. El script de inicio adapta la configuración de Apache al valor de `PORT`; por ello, normalmente no es necesario crear esta variable manualmente.

## 4. Configurar las variables de entorno

Dentro del servicio de Render, abrir `Environment` y registrar las siguientes variables.

### Configuración de Laravel

| Variable | Valor |
|---|---|
| `APP_NAME` | `SGRS JLO` |
| `APP_ENV` | `production` |
| `APP_KEY` | Clave generada en el paso 2 |
| `APP_DEBUG` | `false` |
| `APP_URL` | URL HTTPS asignada por Render |
| `APP_LOCALE` | `es` |
| `APP_FALLBACK_LOCALE` | `es` |
| `LOG_CHANNEL` | `stderr` |
| `LOG_LEVEL` | `warning` |

### Conexión a MySQL

| Variable | Valor |
|---|---|
| `DB_CONNECTION` | `mysql` |
| `DB_HOST` | Host entregado por el proveedor |
| `DB_PORT` | Puerto entregado por el proveedor |
| `DB_DATABASE` | Nombre de la base de datos |
| `DB_USERNAME` | Usuario MySQL |
| `DB_PASSWORD` | Contraseña MySQL |
| `DB_CHARSET` | `utf8mb4` |
| `DB_COLLATION` | `utf8mb4_unicode_ci` |

Si el proveedor exige TLS/SSL, configurar también `MYSQL_ATTR_SSL_CA` con la ruta del certificado CA disponible dentro del contenedor. No agregar esta variable cuando el proveedor no la requiera.

### Sesiones, caché y colas

| Variable | Valor |
|---|---|
| `SESSION_DRIVER` | `database` |
| `SESSION_LIFETIME` | `120` |
| `CACHE_STORE` | `database` |
| `QUEUE_CONNECTION` | `sync` |

Estas opciones utilizan la base de datos. Las migraciones del proyecto crean las tablas necesarias para sesiones, caché y colas. Se utiliza `sync` porque este despliegue no configura un proceso worker independiente.

### Ejecución de migraciones

| Variable | Valor |
|---|---|
| `RUN_MIGRATIONS` | `true` |

Cuando esta variable está en `true`, el script de inicio ejecuta:

```bash
php artisan migrate --force
```

Laravel aplica solamente las migraciones pendientes. La conexión MySQL debe estar configurada correctamente antes del primer despliegue.

No activar `APP_DEBUG=true` en producción y no guardar contraseñas ni claves dentro del repositorio.

## 5. Almacenamiento de imágenes y archivos

La aplicación guarda imágenes de vehículos, personal, marcas y usuarios en el disco público de Laravel, cuya ubicación física es:

```text
/var/www/html/storage/app/public
```

Render utiliza un sistema de archivos efímero por defecto. Esto significa que los archivos guardados dentro del contenedor pueden perderse cuando el servicio se reinicia o se vuelve a desplegar.

Para conservar las imágenes cargadas por los usuarios:

1. Abrir el servicio web en Render.
2. Ingresar a la sección `Disks`.
3. Seleccionar `Add Disk`.
4. Configurar el disco persistente.
5. Establecer exactamente esta ruta como `Mount Path`:

```text
/var/www/html/storage/app/public
```

6. Guardar los cambios y esperar a que Render complete el nuevo despliegue.

El proyecto crea el enlace simbólico `public/storage` para que Laravel pueda mostrar los archivos guardados en el disco público. El script de inicio conserva ese enlace durante los reinicios.

Los discos persistentes requieren un servicio de pago de Render. Los servicios Free no ofrecen discos persistentes y no conservan los archivos locales entre reinicios o despliegues. Para una demostración se puede utilizar el nivel gratuito, pero no debe considerarse almacenamiento permanente para fotografías o archivos reales.

Al conectar un disco persistente, Render mantiene el servicio en una sola instancia y los despliegues pueden producir una breve interrupción. Revisar las [limitaciones de los discos persistentes](https://render.com/docs/disks) antes de habilitarlos.

## 6. Ejecutar el despliegue

Antes de iniciar, verificar que:

- La base de datos MySQL esté creada y acepte conexiones remotas.
- Todas las variables de entorno estén registradas.
- `APP_KEY` tenga un valor válido.
- `RUN_MIGRATIONS=true` esté configurado.

Luego, seleccionar `Create Web Service` o `Deploy Web Service`.

Render descargará el repositorio y construirá la imagen a partir del Dockerfile. En esa construcción, el proyecto:

1. Instala las extensiones PHP necesarias para Laravel y MySQL.
2. Instala las dependencias PHP de producción mediante Composer.
3. Instala las dependencias frontend mediante `npm ci`.
4. Compila los estilos con `npm run build`.
5. Prepara los directorios y permisos de almacenamiento.

Al iniciar el contenedor, `docker/entrypoint.sh` configura el puerto, prepara el almacenamiento, genera la caché de configuración y ejecuta las migraciones pendientes si `RUN_MIGRATIONS=true`. Finalmente, Apache atiende las solicitudes utilizando el directorio público de Laravel.

Revisar las secciones `Events` y `Logs` del servicio hasta que Render muestre el estado `Live`.

## 7. Preparar los permisos y crear el administrador

Después del primer despliegue, se debe sincronizar el catálogo de permisos con las rutas administrativas.

Desde la opción `Shell` del servicio en Render, ejecutar:

```bash
php artisan permissions:sync-routes
```

Este comando registra los módulos, permisos y asociaciones de rutas utilizados por el panel administrativo.

### Crear la primera cuenta administradora

No ejecutar `php artisan db:seed` en producción. El `DatabaseSeeder` del repositorio también ejecuta seeders con datos de desarrollo y un usuario administrador de demostración. No se deben cargar esas cuentas ni esos registros en la base de datos real.

Para crear la cuenta institucional, abrir Tinker desde la Shell:

```bash
php artisan tinker
```

Dentro de Tinker, ejecutar el siguiente ejemplo y reemplazar todos los datos de muestra por los datos autorizados:

```php
$tipo = \\App\\Models\\UserType::firstOrCreate(
    ['name' => 'Administrador'],
    ['description' => 'Usuario con acceso administrativo al sistema.']
);

\\App\\Models\\User::create([
    'name' => 'Nombre',
    'last_name' => 'Apellido',
    'dni' => '12345678',
    'email' => 'admin@dominio.gob.pe',
    'password' => 'CAMBIAR_POR_UNA_CLAVE_SEGURA',
    'email_verified_at' => now(),
    'user_type_id' => $tipo->id,
    'is_admin' => true,
    'is_active' => true,
]);
```

El modelo de usuario aplica el hash de la contraseña automáticamente. El DNI debe cumplir las restricciones de la base de datos y no estar registrado previamente. Utilizar una contraseña única y privada; no incluirla en este documento ni en el repositorio.

La Shell de Render no está disponible en los servicios Free. Para ejecutar estos comandos se necesita un plan compatible con Shell o un entorno administrativo seguro que pueda conectarse a la base de datos de producción. No crear rutas web temporales para registrar al administrador.

## 8. Verificar la instalación

Cuando el servicio esté en estado `Live`, abrir su URL HTTPS y comprobar:

- La ruta `/up` responde correctamente.
- La pantalla de inicio de sesión carga sin errores.
- La cuenta administradora puede iniciar sesión.
- El Dashboard y los módulos administrativos muestran su contenido.
- Los formularios pueden consultar, registrar, editar y eliminar información según los permisos.
- Las imágenes se pueden cargar y visualizar.
- Los archivos continúan disponibles después de un reinicio, si se configuró el disco persistente.
- No se muestran errores de depuración ni información sensible.

## 9. Publicar actualizaciones

Cuando se realicen cambios en el código:

1. Confirmar que los cambios estén publicados en la rama `main` de GitHub.
2. Verificar que el servicio de Render esté conectado a esa rama y tenga habilitado el despliegue automático. Si no, iniciar un despliegue manual.
3. Revisar `Events` y `Logs` durante la construcción y el arranque.
4. Si la actualización incluye migraciones, respaldar la base de datos antes del despliegue.
5. Si se agregaron o modificaron rutas o permisos administrativos, volver a ejecutar `php artisan permissions:sync-routes`.
6. Confirmar que el servicio vuelva al estado `Live`.

No cambiar `APP_KEY` durante una actualización normal.

## 10. Problemas frecuentes

| Problema | Qué revisar |
|---|---|
| Render no detecta el servicio | Runtime Docker, ruta del Dockerfile y registros de construcción |
| Error de conexión a MySQL | Host, puerto, nombre de la base de datos, usuario, contraseña y requisitos TLS/SSL |
| Error HTTP 500 | `APP_KEY`, conexión MySQL y registros de Render |
| Tabla no encontrada | Que `RUN_MIGRATIONS=true` y las migraciones hayan terminado correctamente |
| Panel sin módulos o permisos | Ejecutar `php artisan permissions:sync-routes` |
| Imágenes que no cargan | Disco persistente, ruta de montaje y enlace `public/storage` |
| El servicio no inicia | Revisar `Events` y `Logs`, especialmente el puerto `PORT` y el inicio de Apache |

## 11. Referencias

- [Repositorio SGRS JLO](https://github.com/ErickCJS/project-topicos)
- [Render: Web Services](https://render.com/docs/web-services)
- [Render: Docker](https://render.com/docs/docker)
- [Render: variables de entorno](https://render.com/docs/configure-environment-variables)
- [Render: discos persistentes](https://render.com/docs/disks)
- [Render: servicios gratuitos y sus limitaciones](https://render.com/docs/free)
- [Render: Shell y SSH](https://render.com/docs/ssh)
- [Laravel 12](https://laravel.com/docs/12.x)
