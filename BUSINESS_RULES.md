# Reglas de negocio — Mi Billetera

Reglas de dominio implementadas en el proyecto. Para el diseño técnico ver [ARCHITECTURE.md](ARCHITECTURE.md).

---

## 1. Usuarios y roles

- Existen dos roles: **`admin`** y **`user`**. Todo usuario nuevo (registro por email o Google) queda como **`user`** por defecto.
- El rol **no** es asignable por asignación masiva (`role` fuera de `$fillable`): nadie puede auto-otorgarse `admin` desde el registro. Solo se cambia desde el panel de administración.
- Solo un **admin** puede acceder a `/admin/users` y **reasignar roles** (User ↔ Admin).
- Un admin **no puede quitarse a sí mismo** el rol de administrador (evita quedar sin acceso).
- **Autorización de cuentas nuevas:** toda cuenta nueva (registro por email o Google) queda **pendiente** (`approved_at` null) y no puede usar la app hasta que un admin la **apruebe** en `/admin/users`. Mientras tanto el middleware `CuentaAprobada` la manda a `/cuenta/pendiente`, donde solo puede salir, descargar sus datos o eliminar la cuenta. Las cuentas que ya existían al agregar esto quedaron aprobadas.
  - Cada admin recibe una alerta en la campanita cuando alguien se registra, y en Ajustes ve cuántas cuentas esperan.
  - Un admin puede **rechazar** una cuenta pendiente (se borra) o **suspender** el acceso de una aprobada (vuelve a pendiente, sus datos quedan). Una cuenta en uso no se rechaza: se suspende.
  - Un **admin** está siempre aprobado y no se le puede suspender el acceso; hacer admin a alguien lo aprueba.
- **Estadísticas de uso** (`/admin/stats`, solo admin): únicamente **totales anónimos** —cuántos, nunca quiénes; sin montos ni notas—, porque la política de privacidad promete no armar perfiles ni analizar cómo usa la app cada persona. Mostrar algo por usuario exige antes cambiar la política y subir `config('legales.version')`. «Activo» = cargó al menos un movimiento a mano en el período (los generados por recurrentes, fijos y cuotas no cuentan).
- El usuario admin inicial se crea por seeder: `admin@mibilletera.test` / `admin1234` (cambiar en producción).

## 2. Datos iniciales de cada usuario

Al crearse un usuario, automáticamente se generan (`SeedDefaultUserData` vía `UserObserver`):

- **Una cuenta** "Efectivo" de tipo `cash` en **ARS**, saldo inicial 0.
- **27 categorías de gasto** y **6 de ingreso** por defecto, con íconos de Tabler (Compras, Alimentos, Transporte, Sueldo, etc.), marcadas como `is_system`.
- El sembrado **no se duplica**: si el usuario ya tiene categorías, se omite.

## 3. Cuentas

- Tipos: **efectivo, banco, tarjeta, otro**. Cada cuenta tiene su **moneda**.
- El **saldo es calculado**, nunca se edita a mano:
  `saldo = saldo_inicial + ingresos − gastos − transferencias_salientes + transferencias_entrantes`.
- **No se puede eliminar** una cuenta que tiene movimientos → hay que **archivarla**.
- **Debe existir siempre al menos una cuenta activa** (no archivada): no se puede eliminar la última.
- Las cuentas archivadas se ocultan de las listas de selección (calculadora, etc.) pero conservan su historial.
- Las cuentas son también los **métodos de pago** (en Ajustes: «Cuentas y métodos de pago»). Una cuenta puede marcarse **«Acepta cuotas»** (viene tildado al crear una de tipo Tarjeta).

## 4. Categorías

- Cada categoría es de tipo **gasto** o **ingreso** (no ambas).
- Soportan **subcategorías** (una categoría puede tener `parent_id`).
- El ícono puede ser un **preset de Tabler** o una **imagen propia** subida por el usuario (ej. logo de un comercio), guardada en el disco `public`.
- Se pueden crear/editar/eliminar libremente, incluidas las del set por defecto.
- Al crear una categoría desde la calculadora, queda **seleccionada automáticamente** para la transacción en curso.

## 5. Transacciones (gasto / ingreso)

- Una transacción es de tipo **gasto**, **ingreso** o **transferencia**.
- Gasto e ingreso requieren: **monto > 0**, una **cuenta** y una **categoría** (ambas del usuario). La única excepción son los **importados** (§13), que pueden quedar sin categoría hasta que se la asigne; al editarlos hay que elegirla.
- El **monto** se ingresa con una calculadora que admite operaciones (`+ − × ÷`) evaluadas **de izquierda a derecha**.
- **Moneda**: en una cuenta en la moneda base se elige **pesos o dólares** (pesos ya elegido; p. ej. una compra en dólares con la tarjeta). En una cuenta en otra moneda (p. ej. «Ahorro en dólares»), el movimiento va en la moneda de la cuenta.
- Se puede adjuntar **nota**, **foto** (imagen ≤ 5 MB) y **fecha** (por defecto hoy).
- Solo el dueño puede editar/eliminar sus transacciones.
- **Gasto fijo** (o ingreso fijo): al cargarlo se tilda «Gasto fijo» y se repite solo **cada mes el mismo día** que el primero (si el mes no tiene ese día, cae el último; al mes siguiente vuelve al día original). La repetición del **mes en curso aparece en cuanto se carga o se edita**, aunque su día todavía no haya llegado (queda con su fecha, y ya cuenta en el saldo y en los totales del mes); el 1° de cada mes se genera la de ese mes. Si se cargó con fecha vieja, las que faltan se generan en el acto.
  - Al **editar** una repetición y **destildar** «Gasto fijo», esa es **la última** (baja del servicio): si la del mes ya estaba adelantada, se borra.
  - Si se edita y **queda tildado**, el monto, la categoría, la cuenta y la nota valen para **las repeticiones que vienen**; las ya generadas que ya pasaron no cambian; la adelantada del mes se rehace con los datos nuevos.
  - Se puede tildar al editar un gasto común: arranca a repetirse desde su fecha.
  - Cada gasto fijo está **pagado** o **impago**: el que carga el usuario nace pagado; las repeticiones que genera el sistema, **impagas**. Se marca desde el detalle del movimiento («Marcar como pagado» / «Marcar como impago»). En los listados, el ícono de repetición es **verde** si está pagado y **gris** si no. En Inicio, la tarjeta de **Gastos** filtra en tres toques: solo gastos → solo **gastos fijos impagos** (la tarjeta pasa a «Impagos» con lo que falta pagar del mes) → todo el listado. Es solo una marca: no cambia saldos ni totales. Editar la serie no pierde la marca de una repetición pagada por adelantado.
- **Cuotas**: con una cuenta que acepta cuotas, al cargar un **gasto nuevo** se elige la cantidad (2 a 48). Se escribe el **total**; se guarda la **cuota 1 de N** por total ÷ N (la cuota 1 absorbe los centavos del redondeo) y las cuotas 2…N se generan solas cada mes, el mismo día. No se combina con «Gasto fijo» ni se aplica a ingresos.
  - Una cuota se edita sola; la cantidad de cuotas no se cambia después.
- Si se **borra el gasto que originó** un fijo o unas cuotas y no queda ninguna repetición con fecha ya pasada, se borra también la serie con su repetición adelantada (era un error de carga). Si ya se repitió, la serie sigue y se gestiona en Recurrentes.

## 6. Transferencias

- Mueven dinero de una **cuenta origen** a una **cuenta destino** (deben ser **distintas**).
- No llevan categoría y **no cuentan** como ingreso ni como gasto en los totales ni en los gráficos.
- Efecto en saldos: la cuenta origen baja por `amount`; la destino sube por `transfer_amount`.
- **Entre monedas distintas**: se ingresa por separado el monto que sale (moneda origen) y el que entra (moneda destino).

## 7. Multi-moneda y tipo de cambio

- Cada usuario tiene una **moneda base** (`default_currency`, por defecto **ARS**), configurable en Ajustes.
- Los **totales** de Inicio, Gráficos e Informes se expresan en la moneda base: cada movimiento se convierte con `monto × tipo_de_cambio`.
- Cuando un gasto o ingreso está en una moneda **que no es la base**, se guarda su **cotización** (`1 [moneda] = X [base]`) como `exchange_rate`.
  - Con base en pesos y el movimiento en dólares, se **precarga** desde la API de cotizaciones (la consulta el servidor; la clave nunca llega al navegador) con **el dólar que cada usuario elige en Ajustes → Cotización del dólar**, uno para gastos y otro para ingresos, entre todos los tipos que informa la API (por defecto **tarjeta** para gastos y **blue** para ingresos), de la **fecha del movimiento** (si ese día no hubo, la del último día anterior). Queda **editable**.
  - Sin cotización (sin conexión, error de la API, fecha anterior al 13/11/2026) se carga **a mano**, como siempre. Si el servidor recibe un movimiento en dólares sin cotización (p. ej. sincronizado sin conexión), la busca él; si tampoco hay, lo rechaza pidiéndola.
- La **API de cotizaciones** (dirección y clave) es **una sola para toda la app** y solo la carga un **admin** en esa misma pantalla; se prueba la conexión antes de guardarla y la clave se guarda **cifrada**. Sin cargar nada, se usan las del `.env` (`BAMBUDEV_API_URL`, `BAMBUDEV_API_KEY`).
- El **saldo de una cuenta** cuenta un gasto o ingreso en otra moneda **convertido**: US$ 10 a $ 2.041 bajan la tarjeta $ 20.410.
- Cada movimiento se **muestra en su propia moneda** en las listas; solo los agregados se convierten a base.
- Monedas de referencia disponibles: ARS, USD, EUR, BRL.

## 8. Presupuestos

- Se define un **límite mensual** por **categoría de gasto**, y opcionalmente un **presupuesto total** (global).
- Hay **un presupuesto por categoría** como máximo (upsert): volver a definirlo lo actualiza.
- El **gasto del período** se calcula sobre el **mes actual**, convertido a moneda base.
- La barra de progreso cambia de color: **verde** (< 80 %), **ámbar** (80–100 %), **rojo** (excedido, mostrando cuánto se pasó).

## 9. Transacciones recurrentes

- Una recurrente es una **plantilla** (gasto o ingreso) con **frecuencia** (día/semana/mes/año) e **intervalo** (ej. "cada 2 meses"), fecha de **inicio** y fecha de **fin** opcional.
- El comando `recurring:run` (diario) genera las transacciones **pendientes hasta hoy** con **catch-up**: si el sistema estuvo inactivo, crea todas las ocurrencias que faltaban.
- Tras generar, avanza `next_run_date` según la frecuencia; si supera el `end_date`, la recurrente se **desactiva** sola.
- Se pueden **pausar/reactivar** (`is_active`) y editar/eliminar.
- Las recurrentes generan transacciones en la moneda de la serie. Si es en dólares (con base en pesos), **cada repetición toma la cotización de su fecha** (el dólar que eligió el usuario, como al cargar); las que se generan por adelantado, la de hoy. Si la API no responde, repiten la última cotización conocida.
- Los **gastos fijos** y las **cuotas** (ver §5) son recurrentes mensuales de tipo `fixed` / `installments` que nacen al cargar el gasto. Aparecen en Recurrentes igual que las manuales (se pueden pausar o borrar) y usan un **día ancla** para no correrse en meses cortos. Se generan **hasta fin del mes en curso** (las manuales, hasta hoy). Las cuotas se desactivan solas al generar la última.

## 10. Recordatorios y notificaciones

- Un recordatorio tiene **título**, **hora** y **días de la semana** (vacío = todos los días) y puede estar **activado/desactivado**.
- El comando `reminders:dispatch` (cada minuto) crea una **alerta** (campanita) por cada recordatorio activo cuya **hora ya pasó hoy** y cuyo **día corresponde** — **una sola vez por día por recordatorio**.
- La **campanita** en la barra superior muestra un **badge** con la cantidad de alertas **no leídas**.
- Al **abrir** el panel, todas las alertas se marcan como **leídas** (el badge desaparece).
- Cada alerta se puede **borrar con swipe hacia la izquierda**.
- (Pendiente) La entrega como notificación push del navegador aún no está implementada; por ahora las alertas viven dentro de la app.

## 11. Períodos y reportes

- **Inicio** e **Informes** trabajan por **mes calendario**, con navegación mes anterior/siguiente (no se puede avanzar más allá del mes actual en Inicio).
- **Gráficos** admite tres rangos: **Semana**, **Mes** (por día) y **Año** (por mes).
- **Informes** compara ingresos y gastos del mes contra el **mes anterior** (variación ▲/▼ %) y muestra el desglose por categoría de gastos e ingresos.
- **Gastos fijos** en Informes, Gráficos y el PDF del mes: cuánto suman, qué **% del gasto** del período son (barra fijos | variables), cuánto está **pagado** y cuánto **pendiente**, y cada fijo con su monto y su marca de pago. Informes y el PDF los comparan contra el mes anterior. En Gráficos con el rango **Año** cada fijo aparece una vez, sumado, con los meses que tuvo y lo que falta pagar; además, un gráfico de barras apiladas muestra **fijos y variables de cada mes** del año.
  - Cuenta como fijo todo gasto que pertenece a una serie de tipo «Gasto fijo», **aunque después se haya dado de baja** (sigue contando en los meses en que se pagó). Las cuotas, las recurrentes manuales y los ingresos fijos no entran.
  - El nombre de cada fijo es la **nota de la serie** (si no tiene, la de la repetición, y si tampoco, la categoría).

## 12. Autenticación y permisos

- Acceso por **email/contraseña** o **Google**. Los usuarios de Google no tienen contraseña local (se generan una aleatoria) y quedan con email verificado.
- La verificación de email **no es obligatoria** (el registro entra directo a la app).
- Toda la información está **aislada por usuario**: cada quien solo ve y modifica sus propias cuentas, categorías, transacciones, presupuestos, recurrentes, recordatorios y notificaciones. Las operaciones sobre recursos ajenos responden **403**.

## 13. Importar desde Mercado Pago

- Se sube un reporte de Mercado Pago en CSV y se elige la **cuenta** donde se cargan, que tiene que estar en **ARS**. El archivo se lee en memoria y se descarta: no se guarda. Se reconocen dos, por sus columnas:
  - **Resumen de cuenta** (`account_statement-….csv`, el recomendado): trae **todas** las operaciones (también transferencias enviadas y reservas) y el **nombre** del comercio o de la persona dentro del concepto (`TRANSACTION_TYPE`: «Pago en tienda física Carrefour»). Arranca con un bloque de saldos que se saltea. Importe `TRANSACTION_NET_AMOUNT` en formato argentino (1.534.000,00); fecha `RELEASE_DATE`, solo el día.
  - **Liquidaciones** (`settlement_….csv`): importe `REAL_AMOUNT`, que ya incluye la comisión (una compra de 16.800 con 450 de comisión queda en 17.250); fecha `TRANSACTION_DATE` (con hora), en la zona horaria de la persona. **No trae nombres** (salvo que tenga alguna de las columnas opcionales `COUNTERPART_NAME`, `MERCHANT_NAME`, `STORE_NAME`, `POS_NAME` o `PAYER_NAME`) y **le faltan operaciones**.
- Cada operación pasa a un movimiento: **negativo = gasto, positivo = ingreso**.
  - **Nota**: «nombre · concepto · op. número» («Carrefour · Pago en tienda física · op. 189252074855»); sin nombre, «concepto · op. número». Del nombre se quita el prefijo «Merpago*». Con el número se busca la operación en la app de MP.
  - Las filas con la misma clave se **suman en un solo movimiento**: así vienen los rendimientos diarios en el reporte de liquidaciones (varias filas por día, a veces con el mismo importe).
  - **Dinero reservado** (plata apartada en una reserva de MP, que sigue siendo de la persona) se ofrece **destildado**.
- El número de operación es el mismo en los dos reportes (`REFERENCE_ID` = `SOURCE_ID`), así que se pueden mezclar sin repetir. Una **devolución** llega con el número de la compra y va aparte (clave `…:REFUND`). Si una operación ya importada **sin nombre** llega con nombre, se completa: en el registro, en la nota (si sigue terminando en «op. número») y en lo recordado, si el movimiento ya tiene categoría.
- **Nunca se repite una operación.** La clave es `número:SETTLEMENT` (o `número:REFUND` para una devolución) y queda registrada en `imported_movements`. Reimportar un reporte que se solapa con uno anterior (p. ej. a mitad de mes y después el mes completo) solo ofrece lo nuevo.
  - Lo que se **destilda** en la revisión, y lo importado que después se **borra**, también queda registrado: no se vuelve a ofrecer.
- **Preguntar categorías**: tildado, la revisión muestra un selector por movimiento (los rendimientos vienen con «Intereses» sugerida). Sin tildar, todo entra **sin categoría**, salvo lo que ya tiene una categoría recordada.
- **Categoría recordada por comercio** (solo si el reporte trae el nombre): al importar un movimiento con categoría, o al asignársela después editándolo, se recuerda la categoría de ese comercio (`merchant_categories`, una por usuario, **tipo** y nombre; la última elegida pisa la anterior). La próxima importación la **precarga**, pregunte o no; con la casilla destildada se muestra en la fila y se puede destildar el movimiento si no va. El nombre se compara sin mayúsculas, acentos ni espacios de más («CARREFOUR» = «Carrefour»). Un gasto y un ingreso con el mismo nombre se recuerdan por separado. Si se borra la categoría, se olvida.
- Los movimientos sin categoría cuentan en saldos y totales. En Inicio aparece un acceso «N movimientos sin categoría» que filtra el mes (`?type=uncategorized`); al editarlos se elige la categoría.
- Los importes y las fechas se toman del archivo leído (guardado en la sesión entre la revisión y la confirmación), nunca de lo que manda el navegador. Las categorías elegidas tienen que ser del usuario y del tipo del movimiento.
- Necesita conexión: no pasa por la cola sin conexión.

## 14. Buscar

- Busca **ingresos y gastos** de cualquier fecha (las transferencias no). Los filtros se **combinan** y con uno solo alcanza:
  - **Texto**: contenido en la nota, sin distinguir mayúsculas (`%` y `_` se buscan literales).
  - **Opciones avanzadas** — **Mes**: el mes calendario (del 1 al último día), elegido entre el del primer movimiento y el actual (o el último, si hay movimientos futuros). **Categoría**: una de primer nivel (con sus subcategorías) o **«Sin categoría»**.
- Una categoría ajena o un mes mal escrito en la URL se ignoran.
- Se muestran los **200 más recientes**; la cantidad y los **totales de gastos e ingresos** (en moneda base) son de todo lo encontrado.
