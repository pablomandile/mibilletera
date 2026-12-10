# Mi Billetera 💰

Administrador de gastos personales inspirado en la app **Money Manager**. Permite registrar gastos, ingresos y transferencias entre cuentas, con soporte multi-moneda, presupuestos, transacciones recurrentes, recordatorios y reportes visuales. Pensado para verse bien tanto en escritorio como en mobile (Chrome), e instalable como **PWA**.

> Documentación relacionada: [ARCHITECTURE.md](ARCHITECTURE.md) · [BUSINESS_RULES.md](BUSINESS_RULES.md)

---

## ✨ Funcionalidades

- **Autenticación**: email/contraseña + **Google** (OAuth vía Socialite). Recuperación de contraseña.
- **Roles**: `admin` y `user` (por defecto). Panel de administración para reasignar roles.
- **Carga de transacciones** con una pantalla tipo calculadora: **Gasto / Ingreso / Transferencia**, grilla de categorías, teclado con operaciones, nota, foto adjunta y fecha.
- **Categorías** propias y subcategorías, con íconos de [Tabler](https://tabler.io/icons) o **imagen subida** (ej. logo de un comercio).
- **Cuentas** múltiples (efectivo, banco, tarjeta, otro) con **saldo calculado** y **multi-moneda** (ARS/USD/EUR/BRL) con tipo de cambio manual.
- **Transferencias** entre cuentas, incluso de distinta moneda.
- **Importar de Mercado Pago**: se sube el resumen de cuenta (o el reporte de liquidaciones) en CSV y se cargan gastos e ingresos con el nombre del comercio, sin repetir lo ya importado; opcionalmente se elige la categoría de cada uno, y la de cada comercio se recuerda.
- **Buscar** ingresos y gastos de cualquier fecha por texto de la nota y, en opciones avanzadas, por mes y por categoría (o sin categoría), con los totales de lo encontrado.
- **Inicio**: lista de movimientos por fecha + totales del mes (en moneda base), con acceso a los que quedaron sin categoría.
- **Gráficos**: torta por categoría, barras ingreso/gasto y línea de tendencia (Semana / Mes / Año).
- **Informes**: resumen mensual con comparación contra el mes anterior y desglose por categoría.
- **Presupuestos** por categoría y global, con barra de progreso gasto vs. límite.
- **Recurrentes**: transacciones automáticas periódicas generadas por un comando programado (con catch-up).
- **Recordatorios** + **campanita de notificaciones** (badge de no leídos, panel, swipe para borrar).
- **Herramientas** (portadas de CalculAR): **Descuento con tope** (cuánto gastar para aprovechar entero un reintegro con tope y cuánto pagás de verdad) y **Rendimiento de tu cuenta** (cuánto rinde por día, semana, mes y año el saldo de Mercado Pago o un banco, con TNA/TEA y tope; completa el saldo desde una cuenta y lo compara con la inflación del último mes del INDEC, que trae de la API de CalculAR).
- **Ajustes**: perfil, moneda predeterminada, tema claro/oscuro, vibración del teclado, gestión de categorías y cuentas, y **Acerca de** (autor y contacto).
- **Responsive** (sidebar en PC / barra inferior con botón **+** en mobile) + **PWA instalable**.

---

## 📥 Importar de Mercado Pago

En **Ajustes → Herramientas → Importar de Mercado Pago** (`/importar`):

1. **Bajá el reporte** desde Mercado Pago en CSV. Se aceptan dos:
   - **Resumen de cuenta** (`account_statement-….csv`) — **el recomendado**: trae todas las operaciones (pagos, transferencias enviadas y recibidas, servicios, reservas, rendimientos) y el **nombre del comercio o de la persona** («Pago en tienda física Carrefour»).
   - **Reporte de liquidaciones** (`settlement_v2-….csv`): no trae nombres y le faltan operaciones (por ejemplo, las transferencias enviadas).
2. **Elegí la cuenta** donde se cargan (en pesos) y si querés **preguntar categorías**: tildado, la revisión muestra un selector por movimiento; sin tildar, quedan sin categoría para asignarlas después desde Inicio («N movimientos sin categoría»).
3. **Revisá** la lista: se puede destildar lo que no va (por ejemplo, una transferencia entre cuentas propias). Lo destildado no se vuelve a ofrecer. El **dinero reservado** viene destildado, porque sigue siendo tuyo.
4. **Importá**: vuelve a Inicio en el mes importado.

Cómo se comporta:

- **Nunca repite un movimiento**: cada operación se registra por su número. Se puede importar a mitad de mes y después el mes completo (solo agrega lo nuevo), o mezclar los dos tipos de reporte, que comparten el número de operación.
- **Nota** del movimiento: «nombre · concepto · op. número» («Carrefour · Pago en tienda física · op. 189252074855»). Con el número se encuentra la operación en la app de Mercado Pago.
- **Recuerda la categoría de cada comercio**: si a «Carrefour» le asignás «Supermercado» (al importar o después, editando el movimiento), la próxima importación lo trae con esa categoría.
- Si algo ya importado **sin nombre** (desde el reporte de liquidaciones) llega después con nombre, se completa.
- El archivo se lee en memoria y se descarta. Necesita conexión.

Reglas completas en [BUSINESS_RULES.md §13](BUSINESS_RULES.md).

---

## 🔎 Búsqueda

La lupa de la barra superior (en mobile) o «Buscar» en la barra lateral (en escritorio) abre la pantalla de búsqueda (`/transactions/search`), que encuentra **ingresos y gastos de cualquier fecha**:

- **Texto**: lo que aparece en la nota (por ejemplo, el nombre de un comercio importado).
- **Opciones avanzadas**: **mes** (desde el de tu primer movimiento hasta el actual) y **categoría**, incluida **«Sin categoría»** para encontrar lo importado que falta asignar.

Los filtros se combinan, y con uno solo alcanza (por ejemplo, todo «Supermercado» de octubre sin escribir nada). Arriba de los resultados se ven la cantidad y los **totales de gastos e ingresos** de lo encontrado, en la moneda base. Se listan los 200 más recientes. Desde cada resultado se abre el detalle para editarlo o borrarlo.

Reglas en [BUSINESS_RULES.md §14](BUSINESS_RULES.md).

---

## 🧰 Stack

| Capa | Tecnología |
|------|------------|
| Backend | Laravel **12** (PHP 8.2+), MySQL |
| Puente SPA | Inertia.js **2** + Ziggy |
| Frontend | Vue **3** + Vite 7 |
| UI | **PrimeVue 4** + Tailwind CSS 3 + `tailwindcss-primeui` |
| Íconos | `@tabler/icons-vue` (categorías) + PrimeIcons |
| Gráficos | Chart.js (vía componente `Chart` de PrimeVue) |
| Auth | Laravel Breeze (email/password) + Laravel Socialite (Google) |
| Tests | PHPUnit 11 |

---

## 🚀 Puesta en marcha

**Requisitos:** PHP 8.2+, Composer, Node 18+, MySQL (o MariaDB). En Windows se probó con **Laragon**.

```bash
# 1. Dependencias
composer install
npm install

# 2. Entorno
cp .env.example .env
php artisan key:generate
# Configurar en .env: DB_DATABASE=mibilletera, DB_USERNAME, DB_PASSWORD

# 3. Base de datos (crear la DB "mibilletera" y luego)
php artisan migrate --seed
php artisan storage:link

# 4. Frontend
npm run build       # o `npm run dev` para desarrollo con hot-reload

# 5. Servir
php artisan serve   # http://127.0.0.1:8000  (o vhost de Laragon)

# 6. Tareas programadas (recurrentes + recordatorios)
php artisan schedule:work
```

### Usuarios sembrados (`--seed`)

| Rol | Email | Contraseña |
|-----|-------|-----------|
| Admin | `admin@mibilletera.test` | `admin1234` |
| Usuario | `test@example.com` | `password` |

> ⚠️ Cambiá estas contraseñas antes de cualquier despliegue real.

---

## ⚙️ Configuración opcional

### Google OAuth
En `.env`:
```
GOOGLE_CLIENT_ID=...
GOOGLE_CLIENT_SECRET=...
GOOGLE_REDIRECT_URI="${APP_URL}/auth/google/callback"
```
La URI de redirección debe coincidir con `APP_URL` y estar registrada en Google Cloud Console → Credenciales.

### Correo (reseteo de contraseña, etc.)
Por defecto `MAIL_MAILER=log` (los mails van al log). Para envío real (ej. Hostinger):
```
MAIL_MAILER=smtp
MAIL_HOST=smtp.hostinger.com
MAIL_PORT=465
MAIL_SCHEME=smtps
MAIL_USERNAME=tu-casilla
MAIL_PASSWORD=...
MAIL_FROM_ADDRESS="tu-casilla"
```

---

## 🧪 Tests

```bash
php artisan test
```
Suite de feature tests que cubre: sembrado de datos por usuario, carga de gastos/ingresos, transferencias, conversión multi-moneda, presupuestos, informes, recurrentes (con catch-up), recordatorios, notificaciones, roles, ajustes, importación de Mercado Pago (los dos formatos, sin repetir, categorías recordadas) y búsqueda con filtros.

---

## 🗓️ Comandos programados

| Comando | Frecuencia | Descripción |
|---------|-----------|-------------|
| `php artisan recurring:run` | diario 00:05 | Genera las transacciones recurrentes pendientes (con catch-up). |
| `php artisan reminders:dispatch` | cada minuto | Crea alertas (campanita) para recordatorios cuya hora ya pasó hoy. |

En producción, un cron debe ejecutar `php artisan schedule:run` cada minuto.

---

## 📌 Estado y pendientes

**Completo:** auth + roles, carga con calculadora, cuentas multi-moneda, transferencias, gráficos, informes, presupuestos, recurrentes, recordatorios + notificaciones, ajustes, importación de Mercado Pago, búsqueda con filtros por mes y categoría, responsive + PWA.

**Pendiente (opcional):**
- Configurar credenciales reales de Google OAuth y SMTP.
- Traducir al español los mensajes de validación de Laravel (`lang/es`).
- Push real de recordatorios (Web Push).
- Limpieza de archivos remanentes de Breeze sin uso (`AuthenticatedLayout.vue`, `Profile/Partials/*`, `Welcome.vue`).
- Optimizar el bundle JS (code-splitting de íconos).
