# Guía de integración — `g-efac/laravel`

Guía completa para integrar la emisión de e-CF (facturación electrónica DGII, República
Dominicana) en una aplicación Laravel 12 usando `g-efac/laravel` y el SDK `g-efac/sdk`.

El [README](../README.md) es el resumen de instalación. Este documento es el manual: qué
significa cada concepto, qué se envía por el cable, qué se recibe, cómo manejar errores y
reintentos, y una implementación de referencia de punta a punta.

---

## Contenido

1. [Qué hace este paquete y qué no](#1-qué-hace-este-paquete-y-qué-no)
2. [Vocabulario](#2-vocabulario)
3. [Requisitos e instalación](#3-requisitos-e-instalación)
4. [Configuración](#4-configuración)
5. [El flujo de una emisión](#5-el-flujo-de-una-emisión)
6. [Construir la factura](#6-construir-la-factura)
7. [Qué se envía](#7-qué-se-envía)
8. [Qué se recibe](#8-qué-se-recibe)
9. [Idempotencia](#9-idempotencia)
10. [Estados y espera del veredicto](#10-estados-y-espera-del-veredicto)
11. [Reimpresiones y QR](#11-reimpresiones-y-qr)
12. [Errores](#12-errores)
13. [Reintentos](#13-reintentos)
14. [Timeouts](#14-timeouts)
15. [Caché del token](#15-caché-del-token)
16. [Ambiente DGII](#16-ambiente-dgii)
17. [Multi-emisor](#17-multi-emisor)
18. [Logging y seguridad](#18-logging-y-seguridad)
19. [Pruebas en tu aplicación](#19-pruebas-en-tu-aplicación)
20. [Implementación de referencia](#20-implementación-de-referencia)
21. [Checklist de producción](#21-checklist-de-producción)
22. [Alcance actual](#22-alcance-actual)
23. [Referencia rápida](#23-referencia-rápida)

---

## 1. Qué hace este paquete y qué no

Hay tres capas, y conviene tenerlas claras porque la documentación se reparte entre ellas:

```
tu aplicación Laravel
        │
        ├─ g-efac/laravel   ← este paquete: service provider, fachada, config/efac.php
        │                     No tiene API propia. Es cableado.
        │
        ├─ g-efac/sdk       ← el SDK: EfacClient, Invoice, Invoices, excepciones, resultados
        │                     Aquí vive todo lo que llamas realmente.
        │
        └─ API /v1 de G-eFac (HTTP)  ← el servidor: firma, secuencias e-NCF, DGII
```

`g-efac/laravel` aporta exactamente cuatro cosas:

| Aporte | Detalle |
|---|---|
| Registro en el contenedor | `EfacClient` como **singleton**, construido desde `config/efac.php` |
| Fachada `Efac` | `Efac::invoices()` → el mismo singleton |
| Archivo de configuración | `config/efac.php` publicable, con siete claves por `.env` |
| Adaptadores | Caché de Laravel → PSR-16 (token) y el logger de Laravel → PSR-3 |

**No incluye** — deliberadamente — comandos Artisan, jobs en cola, modelos Eloquent,
migraciones ni eventos. Cómo llames al cliente (síncrono, desde tu propio job, desde tu
propio comando) es decisión de tu aplicación. La [sección 20](#20-implementación-de-referencia)
muestra una forma concreta de hacerlo, como referencia, no como imposición.

---

## 2. Vocabulario

Sin estos términos el resto de la guía no se entiende.

| Término | Definición |
|---|---|
| **e-CF** | Comprobante Fiscal Electrónico. El documento XML firmado que se envía a DGII. |
| **e-NCF** | Número de Comprobante Fiscal Electrónico: la identidad del documento, p. ej. `E310000000001`. En el SDK se llama `encf`. **Es un recurso fiscal con seguimiento legal**: cada emisión consume uno de una secuencia autorizada, y no se puede "devolver". |
| **tipo** | Clase de comprobante: `31` crédito fiscal, `32` consumo, `33` nota de débito, `34` nota de crédito, `41` compras, `44` regímenes especiales, `45` gubernamental, `46` exportaciones. En el SDK: `EcfTipo`. |
| **RNC** | Registro Nacional del Contribuyente: 9 dígitos, o 11 cuando es una cédula usada como RNC. |
| **emisor** | El contribuyente que emite. Se deriva de las credenciales OAuth2 — **no se envía en el cuerpo**. |
| **trackId** | Identificador que DGII asigna a la transmisión. Sirve para rastrear el envío en sus sistemas. |
| **código de seguridad** | Seis caracteres derivados de la firma digital. Va impreso en la Representación Impresa y forma parte de la URL del QR. |
| **QR / Representación Impresa (RI)** | El "timbre" que se imprime en la factura de papel o PDF: una URL de verificación en DGII y su imagen QR. |
| **estado** | Dónde está el documento en su ciclo de vida. Ver [sección 10](#10-estados-y-espera-del-veredicto). |
| **terminal** | Un estado del que ya no se sale: `AceptadoDgii`, `AceptadoCondicional`, `RechazadoDgii`. |
| **contingencia** | Emisión hecha mientras DGII no estaba disponible, bajo el régimen de contingencia. |
| **discrepancia** | La plataforma y DGII no coinciden en lo que dicen del mismo documento. Requiere revisión humana. |
| **idempotencia** | Que repetir la misma petición no produzca un segundo efecto. Ver [sección 9](#9-idempotencia). |
| **ambiente** | El entorno DGII contra el que se emite: pruebas, certificación o producción. Ver [sección 16](#16-ambiente-dgii). |

---

## 3. Requisitos e instalación

| Requisito | Versión |
|---|---|
| PHP | >= 8.2 |
| Laravel | **12.x únicamente** |
| Extensiones | las estándar de Laravel; nada adicional |

```bash
composer require g-efac/laravel
```

Laravel 11 **no** está soportado. No es purismo: cada release 11.x depende de correcciones
de seguridad que solo existen en 12.x, así que instalar este paquete sobre Laravel 11
dejaría la aplicación expuesta a advisories ya resueltos.

El auto-discovery de Composer registra el service provider y el alias `Efac` solo. No hay
que tocar `bootstrap/providers.php` ni ningún otro archivo de arranque.

Guzzle (`guzzlehttp/guzzle` y `guzzlehttp/psr7`) entra como dependencia directa de este
paquete: el bridge construye el cliente HTTP por ti, así que no tienes que elegir uno.

### Estabilidad: `0.x`

`/v1` es **provisional**. Mientras lo sea, este paquete se publica en `0.x` y las versiones
**menores pueden romper compatibilidad**. Fija la versión con `~0.2.0` si necesitas
estabilidad estricta y actualiza leyendo el CHANGELOG. Cuando `/v1` se congele, el paquete
pasa a `1.0.0` y adopta semver en serio.

---

## 4. Configuración

```bash
php artisan vendor:publish --tag=efac-config
```

Crea `config/efac.php`. Publicarlo es **opcional**: el provider hace `mergeConfigFrom`, así
que con solo poner las variables en `.env` ya funciona. Publica el archivo cuando necesites
lógica propia (por ejemplo, elegir el `base_url` según el ambiente).

| Variable `.env` | Clave de config | Por defecto | Significado |
|---|---|---|---|
| `EFAC_BASE_URL` | `efac.base_url` | `https://api.g-efac.com` | URL base de la API. Sin barra final (se recorta sola). |
| `EFAC_CLIENT_ID` | `efac.client_id` | — **obligatoria** | Client id OAuth2. Determina el emisor **y el ambiente**. |
| `EFAC_CLIENT_SECRET` | `efac.secret` | — **obligatoria** | Client secret OAuth2. |
| `EFAC_SCOPE` | `efac.scope` | `efac.v1` | Scope solicitado al token endpoint. |
| `EFAC_CACHE_STORE` | `efac.cache_store` | `null` (store por defecto) | Store de caché de Laravel donde vive el access token. |
| `EFAC_CONNECT_TIMEOUT` | `efac.connect_timeout` | `5` | Segundos para establecer la conexión TCP/TLS. |
| `EFAC_TIMEOUT` | `efac.timeout` | `30` | Segundos para la petición completa. |

`.env` mínimo:

```dotenv
EFAC_BASE_URL=https://api.g-efac.com
EFAC_CLIENT_ID=tu-client-id
EFAC_CLIENT_SECRET=tu-client-secret
```

### Cuándo falla si faltan credenciales

Solo `EFAC_CLIENT_ID` y `EFAC_CLIENT_SECRET` no tienen valor por defecto. Si alguna falta o
está en blanco, el paquete lanza una `RuntimeException` con un mensaje que nombra la
variable — pero **no durante el `boot()` del framework**, sino la primera vez que se
resuelve `EfacClient` del contenedor.

Es deliberado: un fallo duro en el arranque rompería `artisan` en cualquier entorno sin
credenciales — CI, un clone recién hecho, un contenedor corriendo migraciones — donde de
todas formas nadie va a llamar a la API.

Consecuencia práctica: **`config:cache` y `artisan` funcionan sin credenciales**; el error
aparece en el primer uso real. Si quieres detectarlo antes, resuelve el cliente en un
health check:

```php
Route::get('/health/efac', function () {
    app(\Efac\Sdk\EfacClient::class);   // lanza si faltan credenciales

    return response()->json(['efac' => 'configurado']);
});
```

### Cómo se traduce la configuración

El provider construye el cliente así (esto es lo que ocurre por dentro, no tienes que
escribirlo):

```php
EfacClient::builder()
    ->baseUrl(config('efac.base_url'))
    ->credentials(config('efac.client_id'), config('efac.secret'))
    ->scope(config('efac.scope'))
    ->httpClient(new GuzzleHttp\Client([
        'connect_timeout' => config('efac.connect_timeout'),
        'timeout' => config('efac.timeout'),
        'http_errors' => false,
    ]))
    ->requestFactory($psr17)
    ->streamFactory($psr17)
    ->tokenCache(new LaravelCacheAdapter(Cache::store(config('efac.cache_store'))))
    ->logger(app('log'))
    ->build();
```

Si necesitas algo que la config no expone — un handler stack de Guzzle propio, un proxy,
certificados cliente — **rebindea el singleton** en tu `AppServiceProvider`. Los providers
de la aplicación se registran después que los de los paquetes, así que tu binding gana:

```php
// app/Providers/AppServiceProvider.php
public function register(): void
{
    $this->app->singleton(\Efac\Sdk\EfacClient::class, function () {
        $factory = new \GuzzleHttp\Psr7\HttpFactory();

        return \Efac\Sdk\EfacClient::builder()
            ->baseUrl(config('efac.base_url'))
            ->credentials(config('efac.client_id'), config('efac.secret'))
            ->httpClient(new \GuzzleHttp\Client([
                'connect_timeout' => 5,
                'timeout' => 30,
                'proxy' => config('services.proxy'),
            ]))
            ->requestFactory($factory)
            ->streamFactory($factory)
            ->tokenCache(new \Efac\Laravel\LaravelCacheAdapter(\Illuminate\Support\Facades\Cache::store()))
            ->logger(logger()->driver())
            ->build();
    });
}
```

---

## 5. El flujo de una emisión

```
tu código          SDK                       API /v1                    DGII
   │                │                           │                        │
   │ emit($factura, │                           │                        │
   │      $clave)   │                           │                        │
   ├───────────────►│                           │                        │
   │                │ 1. token (si no hay uno    │                       │
   │                │    fresco en caché)        │                       │
   │                ├──POST /connect/token──────►│                       │
   │                │◄──access_token────────────┤                        │
   │                │                           │                        │
   │                │ 2. emisión                 │                       │
   │                ├──POST /v1/invoices────────►│                       │
   │                │   Idempotency-Key: …       │ toma e-NCF            │
   │                │   Authorization: Bearer …  │ genera XML            │
   │                │                            │ firma                 │
   │                │                            ├──transmite───────────►│
   │                │                            │◄──¿veredicto?─────────┤
   │                │◄──200 (terminal) ──────────┤                       │
   │                │   ó 202 + Location (en cola)                       │
   │◄──EmissionResult                            │                       │
   │                │                           │                        │
   │ (si 202) status($encf) / awaitTerminal($encf)                       │
   │                ├──GET /v1/invoices/{encf}──►│──consulta────────────►│
   │◄──IssuedStatus─┤◄───────────────────────────┤                       │
```

Puntos clave del diagrama:

- **El token es automático.** No escribes nada de OAuth. Se pide, se cachea y se renueva
  60 segundos antes de expirar.
- **El e-NCF se consume en el servidor**, en el momento de la emisión — antes de que DGII
  conteste. Por eso la idempotencia importa tanto.
- **`200` vs `202`**: el servidor responde `200` cuando el documento ya llegó a un estado
  terminal, y `202` con cabecera `Location` cuando quedó en cola esperando el veredicto de
  DGII. En ambos casos **el e-CF ya fue emitido**.

---

## 6. Construir la factura

Todo se arma con `Invoice::of(EcfTipo::…)` y termina en `->build()`.

```php
use Efac\Sdk\Enum\EcfTipo;
use Efac\Sdk\Enum\TaxTreatment;
use Efac\Sdk\Invoice\Invoice;
use Efac\Sdk\Invoice\Item;

$factura = Invoice::of(EcfTipo::CreditoFiscal31)
    ->seller('101000001', 'ACME SRL', 'Av. Principal 1')
    ->buyer('130000002', 'Cliente SA', email: 'cxp@cliente.do')
    ->addItem(Item::goods('Widget', qty: 2, unitPrice: 500.00, tax: TaxTreatment::Itbis18))
    ->build();
```

### `Invoice::of(EcfTipo $tipo)` → `InvoiceBuilder`

| Método | ¿Obligatorio? | Clave en el JSON | Notas |
|---|---|---|---|
| `seller(string $rnc, string $name, ?string $address = null)` | **sí** | `seller` | RNC de 9 u 11 dígitos; nombre no vacío |
| `buyer(?string $rnc, ?string $name, ?string $email, ?string $address, ?string $foreignId)` | depende del tipo | `buyer` | Todos opcionales; se omite del JSON si queda vacío |
| `addItem(Item $item)` | **sí, ≥ 1** | `items[]` | Llamable varias veces |
| `payment(?string $method, ?DateTimeInterface $dueDate)` | no | `payment` | `dueDate` se serializa `yyyy-MM-dd` |
| `issueDate(DateTimeInterface $date)` | no | `issueDate` | Omitirlo = "hoy en Santo Domingo" según el servidor |
| `sequenceExpiry(DateTimeInterface $date)` | no | `sequenceExpiry` | Vencimiento de la secuencia autorizada |
| `modifies(ModifiedDocument $doc)` | para 33 y 34 | `modifies` | Documento que la nota modifica |
| `build()` | — | — | Devuelve una `Invoice` inmutable |

Los parámetros de `buyer()` son todos opcionales **por diseño**: un consumo (32) bajo el
umbral no lleva RNC del comprador, y una exportación (46) identifica al comprador por
`foreignId`. Qué exige cada tipo lo decide el servidor, y lo comunica con un `422`.

Usa argumentos nombrados para no equivocar el orden:

```php
->buyer(rnc: '130000002', name: 'Cliente SA', email: 'cxp@cliente.do')
->buyer(name: 'Comprador Extranjero', foreignId: 'US-99-1234567')   // tipo 46
```

### `Item`

Se construye con `Item::goods(...)` o `Item::service(...)` — nunca con `new`. La firma es
idéntica; lo único que cambia es el flag `isService` que va al cable.

```php
Item::goods(
    string $name,
    float $qty,
    float $unitPrice,
    TaxTreatment $tax,
    ?float $amount = null,          // por defecto round($qty * $unitPrice, 2)
    ?Withholding $withholding = null,
);
```

| Parámetro | Clave JSON | Notas |
|---|---|---|
| `$name` | `name` | No puede estar en blanco |
| (fábrica usada) | `isService` | `false` con `goods()`, `true` con `service()` |
| `$qty` | `quantity` | No negativo |
| `$unitPrice` | `unitPrice` | No negativo |
| `$tax` | `tax` | `Itbis18`, `Itbis16`, `Itbis0`, `Exento` |
| `$amount` | `amount` | No negativo. **Siempre se envía**: el servidor suma `items[].amount` al guardar los metadatos del documento emitido |
| `$withholding` | `withholding` | Omitido si es `null` |

Pasa `$amount` explícito cuando tu sistema ya calculó el monto de línea con su propio
redondeo o con descuentos aplicados; si no, deja que el SDK lo calcule.

### `Withholding`

```php
use Efac\Sdk\Invoice\Withholding;

new Withholding(itbisRetenido: 180.0, isrRetenido: 100.0);   // ambos opcionales
```

### `ModifiedDocument` — notas de crédito y débito

```php
use Efac\Sdk\Invoice\ModifiedDocument;

$factura = Invoice::of(EcfTipo::NotaCredito34)
    ->seller('101000001', 'ACME SRL')
    ->buyer('130000002', 'Cliente SA')
    ->addItem(Item::goods('Devolución Widget', qty: 1, unitPrice: 500.00, tax: TaxTreatment::Itbis18))
    ->modifies(new ModifiedDocument(
        ncf: 'E310000000005',            // e-NCF que se modifica — obligatorio
        date: new DateTimeImmutable('2026-07-05'),
        modificationCode: '1',           // obligatorio
        reason: 'Devolución de mercancía',
        otherTaxpayerRnc: '101000001',   // 9 u 11 dígitos si se envía
    ))
    ->build();
```

### Qué valida `build()` y qué no

`build()` valida **solo estructura**, en local, antes de salir a la red:

- `seller` presente, con nombre no vacío
- al menos un ítem, con nombre no vacío
- RNC de 9 u 11 dígitos (sin dígito verificador ni consulta al registro)
- cantidades, precios y montos no negativos
- en `modifies`: `ncf` y `modificationCode` no vacíos

Cualquier violación lanza `InvalidInvoiceException` **sin hacer ninguna petición**.

**No** valida reglas de impuestos, requisitos por tipo, umbrales ni consistencia fiscal.
Esa autoridad es del servidor. Una copia de esas reglas aquí terminaría desviándose y
rechazando comprobantes que el servidor sí acepta. Si el contenido es incorrecto, la
respuesta es un `422` con el mensaje del servidor.

### Fechas: siempre America/Santo_Domingo

`issueDate`, `sequenceExpiry`, `payment.dueDate` y `modifies.date` se serializan como
`yyyy-MM-dd` **convirtiendo primero a `America/Santo_Domingo`** (AST, UTC-4, sin horario de
verano). Es lo mismo que hace el servidor cuando `issueDate` se omite.

Consecuencia: un instante en UTC entre 00:00 y 04:00 pertenece al **día anterior** en
República Dominicana. Si tu aplicación guarda instantes en UTC — como debe —, no formatees
la fecha tú; pasa el `DateTimeInterface` y deja que el SDK convierta.

```php
->issueDate(new DateTimeImmutable('2026-07-29 02:00:00', new DateTimeZone('UTC')))
// va al cable como "2026-07-28" — correcto, es el día vigente en RD
```

---

## 7. Qué se envía

### La petición HTTP

```http
POST /v1/invoices HTTP/1.1
Host: api.g-efac.com
Authorization: Bearer <access_token>
Accept: application/json
Content-Type: application/json
Idempotency-Key: orden-1042
User-Agent: efac-php/0.2.0 php/8.3.0
```

El `Authorization`, el `Accept` y el `User-Agent` los pone el SDK. El `Idempotency-Key` sale
del segundo argumento de `emit()`. **El emisor no viaja en el cuerpo**: sale de las
credenciales con las que se obtuvo el token.

### El cuerpo

Esta factura:

```php
Invoice::of(EcfTipo::CreditoFiscal31)
    ->seller('101000001', 'ACME SRL', 'Av. Principal 1')
    ->buyer('130000002', 'Cliente SA', email: 'cxp@cliente.do')
    ->addItem(Item::goods('Widget', qty: 2, unitPrice: 500.00, tax: TaxTreatment::Itbis18))
    ->payment('credito', new DateTimeImmutable('2026-08-27', new DateTimeZone('America/Santo_Domingo')))
    ->issueDate(new DateTimeImmutable('2026-07-28 09:00:00', new DateTimeZone('America/Santo_Domingo')))
    ->build();
```

produce exactamente este JSON:

```json
{
  "type": "31",
  "seller": {
    "rnc": "101000001",
    "name": "ACME SRL",
    "address": "Av. Principal 1"
  },
  "buyer": {
    "rnc": "130000002",
    "name": "Cliente SA",
    "email": "cxp@cliente.do"
  },
  "items": [
    {
      "name": "Widget",
      "isService": false,
      "quantity": 2,
      "unitPrice": 500,
      "tax": "Itbis18",
      "amount": 1000
    }
  ],
  "payment": {
    "method": "credito",
    "dueDate": "2026-08-27"
  },
  "issueDate": "2026-07-28"
}
```

Regla de serialización: **los miembros opcionales se omiten, no se envían como `null`**.
El servidor interpreta un `issueDate` ausente como "hoy en Santo Domingo", cosa que un
`null` explícito no expresaría igual de bien.

Si necesitas ver el cuerpo sin emitir — para depurar o para un log de auditoría —,
`toWire()` te lo da:

```php
logger()->debug('e-CF a emitir', $factura->toWire());
```

---

## 8. Qué se recibe

### `EmissionResult` — la respuesta de `emit()`

```php
$resultado = Efac::invoices()->emit($factura, 'orden-1042');
```

| Propiedad | Tipo | Significado |
|---|---|---|
| `$resultado->encf` | `string` | El e-NCF asignado, p. ej. `E310000000001`. **Nunca vacío**: si el servidor responde éxito sin `encf`, el SDK lanza `ServerException` en vez de devolver `''` |
| `$resultado->status` | `EcfEstado` | Estado en el momento de responder |
| `$resultado->trackId` | `?string` | Identificador de la transmisión en DGII |
| `$resultado->securityCode` | `?string` | Código de seguridad (6 caracteres) |
| `$resultado->qrUrl` | `?string` | URL del timbre para la Representación Impresa |
| `$resultado->qrImage` | `?string` | PNG del QR como data URI (`data:image/png;base64,…`) |
| `$resultado->httpStatus` | `int` | `200` o `202` |
| `$resultado->statusUrl` | `?string` | Cabecera `Location`; presente cuando quedó en cola |
| `$resultado->isQueued()` | `bool` | `true` si el HTTP fue `202` |
| `$resultado->wasReplayed()` | `bool` | `true` si el servidor repitió una respuesta anterior bajo la misma llave |

JSON de una emisión que ya llegó a estado terminal (`200`):

```json
{
  "encf": "E310000000001",
  "status": "AceptadoDgii",
  "trackId": "7d0f1a2b",
  "securityCode": "aBcDeF",
  "qrUrl": "https://ecf.dgii.gov.do/…",
  "qrImage": "data:image/png;base64,iVBORw0KGgo…"
}
```

Y una que quedó en cola (`202`, con `Location: /v1/invoices/E310000000002`):

```json
{
  "encf": "E310000000002",
  "status": "Queued",
  "trackId": null,
  "securityCode": "aBcDeF",
  "qrUrl": "https://ecf.dgii.gov.do/…",
  "qrImage": "data:image/png;base64,iVBORw0KGgo…"
}
```

> **`202` no es un fallo.** El e-CF fue emitido y el e-NCF ya se consumió. Lo único
> pendiente es el veredicto de DGII. Guarda el `encf` **siempre**, en los dos casos, antes
> de hacer cualquier otra cosa.

Patrón mínimo correcto:

```php
$resultado = Efac::invoices()->emit($factura, "orden-{$orden->id}");

$orden->update([
    'encf' => $resultado->encf,          // guardar SIEMPRE, primero
    'estado_ecf' => $resultado->status->value,
    'qr_url' => $resultado->qrUrl,
    'codigo_seguridad' => $resultado->securityCode,
]);

if ($resultado->isQueued()) {
    ConfirmarEcf::dispatch($orden)->delay(now()->addSeconds(15));
}
```

### `IssuedStatus` — la respuesta de `status()`

```php
$estado = Efac::invoices()->status('E310000000001');
```

| Propiedad | Tipo | Significado |
|---|---|---|
| `$estado->encf` | `string` | El e-NCF consultado |
| `$estado->rncEmisor` | `?string` | RNC del emisor |
| `$estado->discrepancia` | `bool` | La plataforma y DGII no coinciden. **Requiere revisión humana** |
| `$estado->local` | `?IssuedLocal` | Lo que sabe la plataforma. `null` si no tiene registro de ese e-NCF |
| `$estado->dgii` | `?DgiiSnapshot` | Lo que contestó DGII en la última consulta |
| `$estado->isTerminal()` | `bool` | `true` si `local.estado` es terminal. **`false` cuando `local` es `null`** |

`IssuedLocal`:

| Propiedad | Tipo | Significado |
|---|---|---|
| `estado` | `EcfEstado` | Estado local |
| `trackId` | `?string` | Identificador de la transmisión |
| `ruta` | `?string` | Ruta de archivo del documento firmado |
| `intentos` | `int` | Intentos de transmisión a DGII |
| `bloqueadoPor` | `?string` | Motivo por el que la transmisión está bloqueada, si lo está |
| `enContingencia` | `bool` | Emitido bajo régimen de contingencia |
| `generadoEn` | `?DateTimeImmutable` | Cuándo se generó. `null` si el servidor mandó un formato no parseable — el resto de la respuesta se decodifica igual |

`DgiiSnapshot`:

| Propiedad | Tipo | Significado |
|---|---|---|
| `disponible` | `bool` | Si se pudo consultar a DGII |
| `motivo` | `?string` | Por qué no se pudo, cuando `disponible` es `false` |
| `estado` | `?string` | Estado **según DGII** (texto libre de DGII, no el enum) |
| `codigo` | `?int` | Código de DGII |
| `montoTotal`, `totalITBIS` | `?float` | Montos según DGII |
| `fechaEmision`, `fechaFirma` | `?string` | Fechas según DGII, tal cual las manda |
| `rncComprador`, `codigoSeguridad`, `idExtranjero` | `?string` | Según DGII |

> **`status()` no devuelve 404 para un e-NCF desconocido.** Responde `200` con
> `local: null`. Un `local` nulo significa "esta plataforma no tiene registro de ese
> documento en este ambiente" — típicamente porque el e-NCF es de otro ambiente o de otro
> emisor. Comprueba `$estado->local !== null` antes de leer sus campos.

> El estado de DGII (`$estado->dgii?->estado`) es texto de DGII y **no** es el enum
> `EcfEstado`. Para lógica de negocio usa `$estado->local?->estado` y `isTerminal()`; usa
> el snapshot de DGII para mostrar y para investigar discrepancias.

### `InvoiceQr` — la respuesta de `qr()`

Ver [sección 11](#11-reimpresiones-y-qr).

---

## 9. Idempotencia

### La regla

`emit()` **exige** una llave de idempotencia y **no la genera por ti**:

```php
public function emit(Invoice $invoice, string $idempotencyKey): EmissionResult
```

La razón es fiscal, no estética:

> Sin `Idempotency-Key`, reintentar una petición que expiró por timeout puede emitir un
> e-CF duplicado y consumir un segundo e-NCF, que es un recurso fiscal con seguimiento legal.

Un UUID generado dentro de la función que emite sería peor que inútil: cambiaría en cada
reintento y anularía el mecanismo justo cuando hace falta, dando la apariencia de estarlo
usando.

### Cómo elegir la llave

| Buena | Mala |
|---|---|
| `"orden-{$orden->id}"` | `Str::uuid()` generado en el momento de emitir |
| `"factura-{$factura->id}"` | `now()->timestamp` |
| `"nc-{$nota->id}"` | El número de intento |
| Un UUID **persistido en tu tabla** antes de emitir, y reusado en cada reintento | Un hash del cuerpo (cambia si corriges un typo del nombre) |

El criterio: **la llave debe ser estable a través de reintentos y única por documento
fiscal**. Si vive en tu base de datos junto al registro que estás facturando, es correcta.

Longitud máxima: 255 caracteres. Vacía o más larga → `InvalidInvoiceException` (local, sin
petición) o `400` del servidor.

### Qué hace el servidor con la llave

| Situación | Respuesta |
|---|---|
| Llave nueva | Emite normal. `200` o `202` |
| Misma llave, **mismo cuerpo**, emisión ya terminada | Repite la respuesta original **verbatim**, con `Idempotent-Replayed: true`. No emite nada nuevo |
| Misma llave, emisión **todavía en curso** | `409` — `"a request with this Idempotency-Key is already in progress"` |
| Misma llave, **cuerpo distinto** | `409` — `"Idempotency-Key reused with a different request body"` |
| Llave usada en un intento que **falló** (422, 400, …) | La llave se libera: puedes corregir el cuerpo y reintentar con la misma llave |

El "mismo cuerpo" se compara por SHA-256 del JSON crudo. Cambiar un espacio, el orden de
los ítems o un céntimo lo convierte en un cuerpo distinto.

```php
if ($resultado->wasReplayed()) {
    // El servidor repitió una respuesta anterior. No se emitió nada nuevo,
    // no se consumió un segundo e-NCF. Normalmente esto es exactamente lo
    // que quieres que pase cuando un job se reintenta.
}
```

### `emitWithoutIdempotency()`

Existe, y su nombre es incómodo a propósito:

```php
$resultado = Efac::invoices()->emitWithoutIdempotency($factura);
```

Úsalo solo si tu llamador ya garantiza exactly-once por otro medio y puedes justificarlo en
revisión. **Nunca** lo pongas dentro de un job con reintentos.

---

## 10. Estados y espera del veredicto

### `EcfEstado`

| Caso | Valor | Significado | ¿Terminal? |
|---|---|---|---|
| `Draft` | `Draft` | Creado, aún sin validar | no |
| `ValidatedXsd` | `ValidatedXsd` | Pasó la validación de esquema | no |
| `Signed` | `Signed` | Firmado digitalmente | no |
| `Queued` | `Queued` | En cola para transmitir a DGII | no |
| `SentToDgii` | `SentToDgii` | Transmitido, esperando veredicto | no |
| `EnProceso` | `EnProceso` | DGII lo está procesando | no |
| `AceptadoDgii` | `AceptadoDgii` | **Aceptado** | **sí** |
| `AceptadoCondicional` | `AceptadoCondicional` | **Aceptado con observaciones** | **sí** |
| `RechazadoDgii` | `RechazadoDgii` | **Rechazado por DGII** | **sí** |
| `Unknown` | `Unknown` | Un estado que el servidor añadió después de esta versión del SDK | no |

`Unknown` es la red de seguridad: un estado nuevo en el servidor decodifica a `Unknown` en
lugar de romper la deserialización. Trátalo como no terminal y actualiza el SDK.

```php
use Efac\Sdk\Enum\EcfEstado;

match ($estado->local?->estado) {
    EcfEstado::AceptadoDgii, EcfEstado::AceptadoCondicional => $factura->marcarAceptada(),
    EcfEstado::RechazadoDgii => $factura->marcarRechazada(),
    default => null,   // sigue en vuelo; vuelve a consultar más tarde
};
```

> `AceptadoCondicional` es **aceptado**. El comprobante es válido. Las observaciones se
> revisan aparte; no lo trates como un rechazo.

### Consulta puntual: `status()`

```php
$estado = Efac::invoices()->status('E310000000001');
```

Una sola petición, sin espera. Es lo que quieres desde un controlador, un endpoint de
consulta o un job que se reprograma solo.

### Espera activa: `awaitTerminal()`

```php
use Efac\Sdk\Exception\TimeoutException;

try {
    $estado = Efac::invoices()->awaitTerminal('E310000000001', timeoutSeconds: 60);
} catch (TimeoutException $e) {
    // NO es un fallo de emisión. El e-CF se emitió; DGII no dio veredicto
    // dentro de la ventana. $e->lastStatus trae la última observación.
    $ultimo = $e->lastStatus;
}
```

Cómo se comporta:

- Backoff exponencial: espera **1, 2, 4, 8, 8, 8…** segundos entre consultas (tope 8s).
- La **primera consulta siempre ocurre**, sin importar el presupuesto.
- Antes de cada consulta siguiente comprueba si la espera se pasaría del presupuesto; si
  se pasaría, lanza `TimeoutException` en vez de empezar una ronda que no cabe.
- `timeoutSeconds` es el presupuesto de **polling**, independiente de los timeouts HTTP de
  cada petición individual.
- Si una consulta falla (red caída, 500), la excepción **se propaga**: `awaitTerminal` no
  se traga errores.

> **Nunca llames a `awaitTerminal()` dentro de una petición web.** Bloquea el worker de PHP
> durante hasta un minuto o más. Es opt-in precisamente por eso: úsalo en un worker de cola
> o en un comando de consola.

Para una aplicación web bien portada, el patrón preferido no es esperar sino **reprogramar**:
emite, guarda, y despacha un job con `delay()` que consulte `status()` una vez y se vuelva a
reprogramar si aún no es terminal. Ver [sección 20](#20-implementación-de-referencia).

---

## 11. Reimpresiones y QR

`emit()` ya devuelve `qrUrl` y `qrImage`. Guárdalos. Pero si necesitas reimprimir y no los
guardaste — o quieres verificar que lo guardado coincide con el documento archivado —:

```php
$qr = Efac::invoices()->qr('E310000000001');
```

| Propiedad | Tipo | Significado |
|---|---|---|
| `encf` | `string` | El e-NCF |
| `rncEmisor`, `rncComprador` | `?string` | RNC de las partes |
| `fechaEmision`, `fechaFirma` | `?string` | Tal como quedaron en el documento firmado |
| `montoTotal` | `float` | Monto total (`0.0` si el servidor no lo manda) |
| `codigoSeguridad` | `?string` | Código de seguridad |
| `emittedInContingency` | `bool` | Si se emitió bajo contingencia |
| `qrUrl` | `?string` | URL del timbre — **idéntica byte a byte** a la de la emisión original |
| `qrImage` | `?string` | PNG como data URI |

Se reconstruye desde el e-CF firmado que está archivado, así que una reimpresión lleva
exactamente el mismo timbre que la impresión original. Esto es un requisito legal, no una
comodidad.

En Blade:

```blade
<img src="{{ $qr->qrImage }}" alt="Código QR del e-CF {{ $qr->encf }}" width="150" height="150">
<p>e-NCF: {{ $qr->encf }}</p>
<p>Código de seguridad: {{ $qr->codigoSeguridad }}</p>
```

A diferencia de `status()`, este endpoint **sí** devuelve `404` cuando el emisor no tiene
ese e-NCF, y `409` cuando existe el registro pero falta el archivo del documento firmado.

---

## 12. Errores

Todas las respuestas de error son RFC 7807 (`application/problem+json`) y llegan como
excepciones tipadas. **No tienes que mirar códigos de estado.**

| Excepción | HTTP | Significado |
|---|---|---|
| `InvalidInvoiceException` | — | Validación local, antes de salir a la red |
| `ValidationException` | 400, 422 | El servidor rechazó el contenido |
| `AuthException` | 401, 403 | Credenciales inválidas, token rechazado, o sin permiso sobre el recurso |
| `NotFoundException` | 404 | Este emisor no tiene ningún e-CF con ese e-NCF |
| `ConflictException` | 409 | Llave de idempotencia en conflicto, secuencia e-NCF agotada, o falta el archivo del e-CF |
| `DgiiUnavailableException` | 502 | DGII no responde |
| `ServerException` | 500 | Fallo inesperado del servidor |
| `TransportException` | — | Falló el cliente HTTP: conexión, DNS, TLS, timeout |
| `TimeoutException` | — | `awaitTerminal()` agotó su presupuesto. **No es un fallo de emisión** |

Todas heredan de `EfacException`, que a su vez extiende `RuntimeException`.

### Qué trae una excepción

```php
use Efac\Sdk\Exception\EfacException;

try {
    $resultado = Efac::invoices()->emit($factura, "orden-{$orden->id}");
} catch (EfacException $e) {
    $e->getMessage();   // detail ?? title ?? "HTTP {status}"
    $e->status;         // ?int — código HTTP
    $e->title;          // ?string — título RFC 7807
    $e->detail;         // ?string — el texto que explica qué pasó
    $e->instance;       // ?string — la URI que falló
    $e->problem;        // array — el cuerpo problem+json completo, decodificado
}
```

`$e->problem` es la vía de escape: trae el cuerpo entero, así que los miembros de extensión
(como `errors` en una validación) siguen accesibles sin volver a leer la respuesta.

### Errores de validación campo por campo

```php
use Efac\Sdk\Exception\ValidationException;

try {
    $resultado = Efac::invoices()->emit($factura, "orden-{$orden->id}");
} catch (ValidationException $e) {
    // $e->problem['errors'] === ['buyer.rnc' => ['requerido para tipo 31']]
    $errores = $e->problem['errors'] ?? [];

    return back()->withErrors(
        collect($errores)->map(fn (array $msgs): string => implode(' ', $msgs))->all()
    );
}
```

### Distinguir los tres `409`

`ConflictException` cubre tres situaciones muy distintas, y `$e->detail` es lo que las
separa:

| `$e->detail` contiene | Qué pasó | Qué hacer |
|---|---|---|
| `already in progress` | Otra petición con la misma llave sigue corriendo | **Reintentar con retraso.** Se resolverá solo: acabará repitiendo la respuesta original |
| `reused with a different request body` | Misma llave, cuerpo distinto | **No reintentar.** Es un bug tuyo: o la llave no es estable, o el cuerpo cambió entre intentos |
| `no available e-NCF sequence` | Se agotó la secuencia autorizada para ese RNC/tipo | **No reintentar.** Requiere acción del operador: solicitar y cargar una secuencia nueva. Alerta a un humano |

```php
use Efac\Sdk\Exception\ConflictException;

try {
    $resultado = $efac->invoices()->emit($factura, $this->claveIdempotencia());
} catch (ConflictException $e) {
    if (str_contains($e->detail ?? '', 'already in progress')) {
        $this->release(30);   // vuelve a la cola, se reintenta en 30s

        return;
    }

    // Secuencia agotada o llave mal usada: ninguna cantidad de reintentos ayuda.
    Log::critical('e-CF bloqueado', ['orden' => $this->orden->id, 'detail' => $e->detail]);
    $this->fail($e);

    return;
}
```

### Integración con el handler de excepciones

```php
// bootstrap/app.php
use Efac\Sdk\Exception\DgiiUnavailableException;
use Efac\Sdk\Exception\InvalidInvoiceException;
use Efac\Sdk\Exception\ValidationException;

->withExceptions(function (Illuminate\Foundation\Configuration\Exceptions $exceptions) {
    $exceptions->render(function (ValidationException $e) {
        return response()->json([
            'message' => $e->detail ?? 'El comprobante fue rechazado.',
            'errors' => $e->problem['errors'] ?? [],
        ], 422);
    });

    $exceptions->render(function (InvalidInvoiceException $e) {
        return response()->json(['message' => $e->getMessage()], 422);
    });

    $exceptions->render(function (DgiiUnavailableException $e) {
        return response()->json([
            'message' => 'DGII no está disponible. El comprobante se emitirá automáticamente.',
        ], 503);
    });
})
```

---

## 13. Reintentos

Esta es la sección que más importa para llevar la integración a producción.

### Qué reintenta el SDK

**Exactamente una cosa**: un `401` descarta el token cacheado, vuelve a autenticarse y
repite la petición **una sola vez**.

Eso es seguro incluso para `emit()`, porque un `401` es un rechazo en la puerta de
autenticación: la petición no llegó a la lógica de emisión, no se emitió ningún e-CF y no
se consumió ningún e-NCF.

### Qué NO reintenta el SDK, y por qué

**No hay backoff ante 5xx, 502 ni timeouts.** Es una decisión de diseño, no una omisión:

1. La política de reintentos depende de tu infraestructura (¿cuántos workers?, ¿qué SLA?,
   ¿la cola ya reintenta?), y el SDK no la conoce.
2. Mantenerla fuera elimina cualquier posibilidad de que el SDK reintente una emisión sin
   llave de idempotencia — que es exactamente el riesgo de e-NCF duplicado.

La política de reintentos es **tuya**, y el lugar natural para ponerla en Laravel es la cola.

### Matriz de reintentos

| Excepción | ¿Reintentable? | Acción recomendada |
|---|---|---|
| `InvalidInvoiceException` | **no** | Bug de código. Falla el job, corrige y vuelve a despachar |
| `ValidationException` (400/422) | **no** | El comprobante está mal. Marca la factura como rechazada, notifica |
| `AuthException` (401/403) | **no** | Credenciales o permisos mal. Alerta a operaciones — reintentar no arregla nada |
| `NotFoundException` (404) | **no** | El e-NCF no existe para este emisor. Revisa el ambiente y el emisor |
| `ConflictException` — `already in progress` | **sí** | `release(30)` |
| `ConflictException` — `different request body` | **no** | Bug tuyo: la llave no es estable |
| `ConflictException` — `sequence` | **no** | Alerta al operador: hay que cargar secuencias |
| `DgiiUnavailableException` (502) | **sí** | `release(60)`, con backoff creciente |
| `ServerException` (500) | **sí, con cautela** | `release()` con backoff. Si persiste, alerta |
| `TransportException` | **sí** | `release()`. **Solo es seguro con llave de idempotencia** |
| `TimeoutException` (de `awaitTerminal`) | **sí** | No re-emitas: vuelve a **consultar**, no a emitir |

### La regla absoluta

> **Nunca reintentes una emisión sin la misma llave de idempotencia que usó el intento
> anterior.**

Un `TransportException` es el caso peligroso: el cliente HTTP se rindió, pero **no sabes si
el servidor recibió y procesó la petición**. Puede que el e-CF esté emitido y el e-NCF
consumido. Con la misma llave, el reintento repite la respuesta original o devuelve un `409`
"en curso" — ninguno de los dos emite un segundo documento. Sin la llave, el reintento emite
un duplicado.

Por eso el patrón correcto es derivar la llave del registro que estás facturando, y que la
derivación no dependa de nada volátil:

```php
private function claveIdempotencia(): string
{
    return "orden-{$this->orden->id}";   // estable entre reintentos, único por documento
}
```

### Dónde poner la política: el job de cola

Laravel ya trae todo lo que hace falta — `$tries`, `backoff()`, `release()`, `fail()`. Un
job que emite es el sitio correcto:

```php
public int $tries = 5;

public function backoff(): array
{
    return [10, 30, 120, 300];   // segundos entre intentos
}
```

`release($segundos)` devuelve el job a la cola y **cuenta como un intento**, así que
`$tries` sigue acotando el total. La implementación completa está en la
[sección 20](#20-implementación-de-referencia).

### Reintentos a nivel de Guzzle (opcional, con cuidado)

Puedes añadir un middleware de reintentos al handler stack rebindeando el singleton
([sección 4](#cómo-se-traduce-la-configuración)). Si lo haces:

> **Restríngelo a `GET`.** `status()` y `qr()` son idempotentes por naturaleza y reintentar
> es seguro y útil. Deja que las emisiones (`POST`) las reintente el job, donde puedes
> distinguir un `409` "en curso" de un `409` "cuerpo distinto" y decidir en consecuencia.

```php
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Middleware;
use Psr\Http\Message\RequestInterface;
use Psr\Http\Message\ResponseInterface;

$stack = HandlerStack::create();

$stack->push(Middleware::retry(
    function (int $intentos, RequestInterface $req, ?ResponseInterface $res = null): bool {
        // Solo GET: las emisiones se reintentan en el job, no aquí.
        if ($req->getMethod() !== 'GET') {
            return false;
        }

        return $intentos < 3 && ($res === null || $res->getStatusCode() >= 500);
    },
    fn (int $intentos): int => 1000 * (2 ** $intentos),   // milisegundos
));
```

Un middleware que reintente `POST /v1/invoices` **no** emite duplicados mientras la llave de
idempotencia viaje en la petición — el servidor la protege. Pero verás `409` "en curso"
donde esperabas una respuesta normal, porque el reintento suele llegar mientras la primera
emisión todavía corre. Es ruido evitable: reintenta en el job.

---

## 14. Timeouts

| Ajuste | Por defecto | Qué acota |
|---|---|---|
| `EFAC_CONNECT_TIMEOUT` | `5` s | Establecer la conexión TCP + handshake TLS |
| `EFAC_TIMEOUT` | `30` s | La petición completa, incluida la respuesta |

Aplican **por petición HTTP**, incluida la petición del token.

`EFAC_TIMEOUT` de 30 segundos es el valor correcto por defecto: una emisión firma un XML y
puede transmitir a DGII de forma síncrona, y no es rápido. Bajarlo aumenta las
`TransportException` sobre emisiones que el servidor sí estaba procesando — es decir,
aumenta los casos ambiguos.

Si operas con una red lenta o desde fuera de RD, sube `EFAC_TIMEOUT` antes que bajarlo. Si
el job puede esperar, un timeout más largo es preferible a un reintento ambiguo.

`timeoutSeconds` de `awaitTerminal()` es otra cosa: es el presupuesto total de **polling**,
y cada consulta de dentro usa los timeouts HTTP de arriba.

Ajusta también el timeout del job para que sea mayor que lo que puede tardar la operación:

```php
public int $timeout = 120;   // > EFAC_TIMEOUT, con margen
```

---

## 15. Caché del token

El SDK pide un token con client-credentials a `/connect/token`, lo cachea y lo renueva
**60 segundos antes** de que expire. No escribes nada de OAuth.

| Aspecto | Comportamiento |
|---|---|
| Dónde | El store de Laravel que indique `EFAC_CACHE_STORE`; `null` = el store por defecto |
| Clave | `efac.token.<32 hex>`, donde el hex es SHA-256 de `baseUrl \| clientId \| scope` |
| TTL | La vida real del token (`expires_in`), mínimo 1 segundo |
| Memoización | Además, se guarda en memoria del proceso, así que dentro de una misma petición no se vuelve a leer la caché |

**El secreto no forma parte de la clave**, a propósito: una clave de caché acaba en listados
de keyspace de Redis y en el slow log, y un access token sobrevive a una rotación de secreto
de todas formas. Incluirlo no aportaría nada y arriesgaría filtrar una credencial.

Como la clave incluye host, `client_id` y scope, dos emisores dentro de la misma aplicación
**nunca** comparten token.

### Qué store usar

| Escenario | Recomendación |
|---|---|
| Un solo servidor, un solo proceso | El store por defecto sirve |
| Varios servidores o varios workers | **Un store compartido**: `redis`, `memcached` o `database`. Con `file` cada servidor mantiene su propio token — funciona, pero multiplica las autenticaciones |
| Tests | `array`. Cada test arranca limpio |

```dotenv
EFAC_CACHE_STORE=redis
```

`php artisan cache:clear` borra el token. No es un problema: la siguiente llamada
simplemente se re-autentica.

---

## 16. Ambiente DGII

El ambiente contra el que se emite — pruebas (TesteCF), certificación (CerteCF) o
producción — **no se configura en este paquete**. Va en el token, derivado de las
credenciales.

Consecuencias prácticas, y las tres importan:

1. **Cambiar de ambiente = cambiar de credenciales.** Usa un `EFAC_CLIENT_ID` /
   `EFAC_CLIENT_SECRET` distinto por ambiente, igual que harías con cualquier otra
   credencial por entorno.
2. **Un e-NCF solo significa algo dentro de su ambiente.** El mismo `E310000000001` nombra
   documentos diferentes en pruebas y en producción.
3. **Consultar un e-NCF de otro ambiente no da error, da vacío.** `status()` responde `200`
   con `local: null`, y `qr()` responde `404`. Si ves eso sobre un documento que sabes que
   emitiste, revisa primero con qué credenciales estás llamando.

```dotenv
# .env.testing / staging
EFAC_CLIENT_ID=tenant-101000001-test
EFAC_CLIENT_SECRET=…

# .env de producción
EFAC_CLIENT_ID=tenant-101000001
EFAC_CLIENT_SECRET=…
```

---

## 17. Multi-emisor

El singleton del contenedor sirve a **un** emisor: el de `config/efac.php`. Si tu
aplicación factura en nombre de varios contribuyentes, construye un cliente por emisor en
lugar de usar la fachada:

```php
namespace App\Services;

use Efac\Laravel\LaravelCacheAdapter;
use Efac\Sdk\EfacClient;
use GuzzleHttp\Client as GuzzleClient;
use GuzzleHttp\Psr7\HttpFactory;
use Illuminate\Support\Facades\Cache;

final class EfacClientFactory
{
    /** @var array<string, EfacClient> */
    private array $clientes = [];

    public function para(Emisor $emisor): EfacClient
    {
        return $this->clientes[$emisor->id] ??= $this->construir($emisor);
    }

    private function construir(Emisor $emisor): EfacClient
    {
        $psr17 = new HttpFactory();

        return EfacClient::builder()
            ->baseUrl(config('efac.base_url'))
            ->credentials($emisor->client_id, $emisor->client_secret)
            ->scope(config('efac.scope'))
            ->httpClient(new GuzzleClient([
                'connect_timeout' => config('efac.connect_timeout'),
                'timeout' => config('efac.timeout'),
            ]))
            ->requestFactory($psr17)
            ->streamFactory($psr17)
            ->tokenCache(new LaravelCacheAdapter(Cache::store(config('efac.cache_store'))))
            ->logger(logger()->driver())
            ->build();
    }
}
```

No hace falta separar la caché por emisor: la clave del token ya incluye el `client_id`, así
que los tokens no se pisan aunque compartan store.

Registra la factory como singleton y resuélvela donde la necesites:

```php
$efac = app(EfacClientFactory::class)->para($orden->emisor);
$resultado = $efac->invoices()->emit($factura, "orden-{$orden->id}");
```

---

## 18. Logging y seguridad

El bridge le pasa al SDK el logger de Laravel. El SDK registra:

| Nivel | Cuándo | Qué |
|---|---|---|
| `debug` | Cada petición | `method`, `path`, `status` |
| `error` | Fallo del cliente HTTP | `method`, `path` |

**Nunca se registran las cabeceras de la petición**, porque llevan el bearer token. Tampoco
se registran los cuerpos.

Reglas para tu propio código:

1. **No pases un `Config` a un logger, un serializador ni un reportador de errores.**
   `__debugInfo()` redacta el secreto para `var_dump()` y `print_r()`, pero `var_export()`,
   un cast a `(array)` y `json_encode()` **no** pasan por ese handler y exponen
   `$clientSecret` en texto plano.
2. **No registres respuestas completas.** `qrImage` es un data URI de varios kilobytes;
   inunda los logs sin aportar nada.
3. **Redacta el secreto en los reportes de errores.** Si usas Sentry, Bugsnag o similares,
   añade `EFAC_CLIENT_SECRET` a la lista de variables censuradas.
4. **Registra el `encf` y la llave de idempotencia** en tus propios logs de emisión. Son los
   dos datos con los que se investiga cualquier incidente después.

```php
Log::info('e-CF emitido', [
    'orden' => $orden->id,
    'encf' => $resultado->encf,
    'clave' => $clave,
    'estado' => $resultado->status->value,
    'en_cola' => $resultado->isQueued(),
    'repetido' => $resultado->wasReplayed(),
]);
```

Para ver el tráfico del SDK en desarrollo, baja el nivel del canal de log a `debug`:

```dotenv
LOG_LEVEL=debug
```

---

## 19. Pruebas en tu aplicación

`EfacClient` e `Invoices` son clases `final`, así que **no se pueden mockear** con Mockery.
Es intencional: el doble correcto no es un mock del SDK, sino un **cliente real sobre un
transporte falso**. Así tu prueba ejercita la serialización, la decodificación y el manejo
de errores de verdad, y solo finge la red.

Guzzle ya viene con el paquete, así que `MockHandler` está disponible sin instalar nada.

> El paquete usa esta misma receta en [`tests/DocsDriftTest.php`](../tests/DocsDriftTest.php),
> que además fija todo lo que esta guía promete: el cuerpo JSON de la
> [sección 7](#7-qué-se-envía), los campos de las respuestas de la
> [sección 8](#8-qué-se-recibe), los tres `409` de la [sección 12](#12-errores) y el
> reintento único ante `401` de la [sección 13](#13-reintentos). Si el SDK cambia, ese
> archivo falla y esta guía se corrige en el mismo cambio en vez de quedarse obsoleta.

```php
namespace Tests;

use Efac\Sdk\EfacClient;
use GuzzleHttp\Client;
use GuzzleHttp\Handler\MockHandler;
use GuzzleHttp\HandlerStack;
use GuzzleHttp\Psr7\HttpFactory;
use GuzzleHttp\Psr7\Response;

trait FingeEfac
{
    /** @param list<Response> $respuestas respuestas de la API, sin contar la del token */
    private function fingirEfac(array $respuestas): MockHandler
    {
        // La primera petición que hace el SDK siempre es la del token.
        $mock = new MockHandler([$this->respuestaToken(), ...$respuestas]);
        $factory = new HttpFactory();

        $this->app->instance(EfacClient::class, EfacClient::builder()
            ->baseUrl('https://api.g-efac.test')
            ->credentials('test-client', 'test-secret')
            ->httpClient(new Client(['handler' => HandlerStack::create($mock)]))
            ->requestFactory($factory)
            ->streamFactory($factory)
            ->build());

        return $mock;
    }

    private function respuestaToken(): Response
    {
        return new Response(200, ['Content-Type' => 'application/json'], (string) json_encode([
            'access_token' => 'token-de-prueba',
            'expires_in' => 3600,
        ]));
    }

    private function respuestaEmision(int $status = 200, array $extra = [], array $headers = []): Response
    {
        return new Response($status, $headers + ['Content-Type' => 'application/json'], (string) json_encode($extra + [
            'encf' => 'E310000000001',
            'status' => 'AceptadoDgii',
            'trackId' => '7d0f1a2b',
            'securityCode' => 'aBcDeF',
            'qrUrl' => 'https://ecf.dgii.gov.do/…',
            'qrImage' => 'data:image/png;base64,iVBORw0KGgo=',
        ]));
    }
}
```

Notas sobre el doble:

- **La primera respuesta de la cola es siempre la del token.** Si tu prueba hace dos
  llamadas a la API, la cola es `[token, respuesta1, respuesta2]` — el token se pide una
  sola vez porque queda memoizado en el proceso.
- **No hace falta `'http_errors' => false`.** El método PSR-18 `sendRequest()` de Guzzle lo
  fuerza internamente, así que un `422` llega al SDK como respuesta, no como excepción de
  Guzzle.
- Si pruebas el camino del `401`, la cola es `[token, 401, token, respuesta]`: el SDK
  descarta el token, vuelve a pedirlo y repite la petición una vez.

### Ejemplos

```php
public function test_emitir_guarda_el_encf(): void
{
    $this->fingirEfac([$this->respuestaEmision()]);

    $orden = Orden::factory()->create();
    EmitirEcf::dispatchSync($orden);

    $this->assertSame('E310000000001', $orden->fresh()->encf);
}

public function test_un_202_deja_la_orden_en_cola(): void
{
    $this->fingirEfac([
        $this->respuestaEmision(202, ['status' => 'Queued'], ['Location' => '/v1/invoices/E310000000001']),
    ]);

    Queue::fake();
    EmitirEcf::dispatchSync(Orden::factory()->create());

    Queue::assertPushed(ConfirmarEcf::class);
}

public function test_un_422_marca_la_orden_como_rechazada(): void
{
    $this->fingirEfac([
        new Response(422, ['Content-Type' => 'application/problem+json'], (string) json_encode([
            'title' => 'Unprocessable Content',
            'status' => 422,
            'detail' => 'El comprador es obligatorio para el tipo 31.',
            'errors' => ['buyer.rnc' => ['requerido para tipo 31']],
        ])),
    ]);

    $orden = Orden::factory()->create();

    try {
        EmitirEcf::dispatchSync($orden);
    } catch (\Throwable) {
        // el job falla a propósito
    }

    $this->assertSame('rechazada', $orden->fresh()->estado_ecf);
}
```

### Verificar lo que se envió

`MockHandler` guarda las peticiones si le pasas un historial:

```php
use GuzzleHttp\Middleware;

$historial = [];
$stack = HandlerStack::create($mock);
$stack->push(Middleware::history($historial));

// …después de ejercitar el código:
$peticion = $historial[1]['request'];   // [0] es la del token
$this->assertSame('orden-42', $peticion->getHeaderLine('Idempotency-Key'));
$this->assertSame('31', json_decode((string) $peticion->getBody(), true)['type']);
```

O más simple, si solo quieres comprobar el cuerpo: llama a `toWire()` sobre la `Invoice`
que construye tu código y compáralo con un array literal. No hace falta red.

---

## 20. Implementación de referencia

Un flujo completo, listo para copiar y adaptar: emitir desde un job, guardar el resultado y
confirmar el veredicto sin bloquear ninguna petición web.

### La tabla

```php
// database/migrations/2026_07_28_000000_add_ecf_to_ordenes.php
public function up(): void
{
    Schema::table('ordenes', function (Blueprint $table) {
        $table->string('encf')->nullable()->unique();
        $table->string('estado_ecf')->nullable()->index();
        $table->string('track_id')->nullable();
        $table->string('codigo_seguridad')->nullable();
        $table->text('qr_url')->nullable();
        $table->text('qr_image')->nullable();
        $table->text('error_ecf')->nullable();
        $table->timestamp('emitida_en')->nullable();
    });
}
```

`encf` es `unique()`: es la última red de seguridad contra un duplicado, y falla ruidosamente
si algo se escapa.

### El job de emisión

```php
namespace App\Jobs;

use App\Models\Orden;
use Efac\Sdk\EfacClient;
use Efac\Sdk\Enum\EcfTipo;
use Efac\Sdk\Enum\TaxTreatment;
use Efac\Sdk\Exception\AuthException;
use Efac\Sdk\Exception\ConflictException;
use Efac\Sdk\Exception\DgiiUnavailableException;
use Efac\Sdk\Exception\InvalidInvoiceException;
use Efac\Sdk\Exception\ServerException;
use Efac\Sdk\Exception\TransportException;
use Efac\Sdk\Exception\ValidationException;
use Efac\Sdk\Invoice\Invoice;
use Efac\Sdk\Invoice\Item;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

final class EmitirEcf implements ShouldQueue, ShouldBeUnique
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 5;

    public int $timeout = 120;   // > EFAC_TIMEOUT

    public function __construct(public readonly Orden $orden)
    {
    }

    /** Evita que dos workers emitan la misma orden a la vez. */
    public function uniqueId(): string
    {
        return "ecf-orden-{$this->orden->id}";
    }

    /** Segundos de espera entre intentos. */
    public function backoff(): array
    {
        return [10, 30, 120, 300];
    }

    public function handle(EfacClient $efac): void
    {
        // Barata y explícita. La llave de idempotencia ya protege contra
        // duplicados; esto solo evita el viaje de red.
        if ($this->orden->encf !== null) {
            return;
        }

        try {
            $resultado = $efac->invoices()->emit($this->armarFactura(), $this->claveIdempotencia());
        } catch (InvalidInvoiceException|ValidationException $e) {
            // El comprobante está mal. Ningún reintento lo arregla.
            $this->orden->update(['estado_ecf' => 'rechazada', 'error_ecf' => $e->detail ?? $e->getMessage()]);
            $this->fail($e);

            return;
        } catch (ConflictException $e) {
            if (str_contains($e->detail ?? '', 'already in progress')) {
                $this->release(30);   // otra emisión con esta llave sigue corriendo

                return;
            }

            // Secuencia agotada, o llave reusada con otro cuerpo: hace falta un humano.
            Log::critical('e-CF bloqueado', ['orden' => $this->orden->id, 'detail' => $e->detail]);
            $this->orden->update(['estado_ecf' => 'bloqueada', 'error_ecf' => $e->detail]);
            $this->fail($e);

            return;
        } catch (AuthException $e) {
            Log::critical('Credenciales de G-eFac inválidas', ['detail' => $e->detail]);
            $this->fail($e);

            return;
        } catch (DgiiUnavailableException|ServerException|TransportException $e) {
            // Transitorios. La llave estable hace seguro el reintento incluso
            // cuando no sabemos si el servidor llegó a procesar la petición.
            Log::warning('Emisión de e-CF reintentable', [
                'orden' => $this->orden->id,
                'excepcion' => $e::class,
                'detail' => $e->detail ?? $e->getMessage(),
            ]);

            $this->release(60);

            return;
        }

        // Guardar SIEMPRE, tanto en 200 como en 202: el e-NCF ya se consumió.
        $this->orden->update([
            'encf' => $resultado->encf,
            'estado_ecf' => $resultado->status->value,
            'track_id' => $resultado->trackId,
            'codigo_seguridad' => $resultado->securityCode,
            'qr_url' => $resultado->qrUrl,
            'qr_image' => $resultado->qrImage,
            'emitida_en' => now(),
            'error_ecf' => null,
        ]);

        Log::info('e-CF emitido', [
            'orden' => $this->orden->id,
            'encf' => $resultado->encf,
            'estado' => $resultado->status->value,
            'repetido' => $resultado->wasReplayed(),
        ]);

        if ($resultado->isQueued()) {
            ConfirmarEcf::dispatch($this->orden)->delay(now()->addSeconds(15));
        }
    }

    /**
     * Estable entre reintentos y única por documento fiscal. Es la propiedad de
     * la que depende toda la seguridad ante reintentos: NO uses aquí un uuid
     * nuevo, la hora, ni el número de intento.
     */
    private function claveIdempotencia(): string
    {
        return "orden-{$this->orden->id}";
    }

    private function armarFactura(): Invoice
    {
        // El RNC y el nombre del emisor son datos de TU aplicación: config/efac.php
        // no los tiene, porque el servidor deriva el emisor de las credenciales.
        // Ponlos donde tenga sentido en tu proyecto (config/empresa.php, la BD, …).
        $factura = Invoice::of(EcfTipo::CreditoFiscal31)
            ->seller((string) config('empresa.rnc'), (string) config('empresa.nombre'))
            ->buyer(
                rnc: $this->orden->cliente->rnc,
                name: $this->orden->cliente->nombre,
                email: $this->orden->cliente->email,
            )
            ->issueDate($this->orden->created_at);

        foreach ($this->orden->lineas as $linea) {
            $factura->addItem(Item::goods(
                name: $linea->descripcion,
                qty: (float) $linea->cantidad,
                unitPrice: (float) $linea->precio_unitario,
                tax: $linea->exento ? TaxTreatment::Exento : TaxTreatment::Itbis18,
                amount: (float) $linea->total,
            ));
        }

        return $factura->build();
    }
}
```

### El job de confirmación

No usa `awaitTerminal()`: consulta una vez y se reprograma. Así ningún worker queda
bloqueado esperando a DGII.

```php
namespace App\Jobs;

use App\Models\Orden;
use Efac\Sdk\EfacClient;
use Efac\Sdk\Enum\EcfEstado;
use Efac\Sdk\Exception\EfacException;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

final class ConfirmarEcf implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 20;

    public function __construct(public readonly Orden $orden)
    {
    }

    public function handle(EfacClient $efac): void
    {
        if ($this->orden->encf === null) {
            return;
        }

        try {
            $estado = $efac->invoices()->status($this->orden->encf);
        } catch (EfacException) {
            $this->release(60);

            return;
        }

        // local es null cuando la plataforma no tiene registro del documento
        // en este ambiente. Casi siempre significa credenciales de otro ambiente.
        if ($estado->local === null) {
            Log::error('e-CF sin registro local', ['encf' => $this->orden->encf]);
            $this->fail(new \RuntimeException('e-CF sin registro local: revisa el ambiente'));

            return;
        }

        $this->orden->update(['estado_ecf' => $estado->local->estado->value]);

        if ($estado->discrepancia) {
            Log::warning('Discrepancia entre la plataforma y DGII', ['encf' => $this->orden->encf]);
        }

        if (! $estado->isTerminal()) {
            $this->release(60);   // sigue en vuelo: vuelve a mirar en un minuto

            return;
        }

        match ($estado->local->estado) {
            EcfEstado::AceptadoDgii,
            EcfEstado::AceptadoCondicional => $this->orden->marcarFacturada(),
            EcfEstado::RechazadoDgii => $this->orden->marcarRechazadaPorDgii($estado->dgii?->motivo),
            default => null,
        };
    }
}
```

### El controlador

```php
namespace App\Http\Controllers;

use App\Jobs\EmitirEcf;
use App\Models\Orden;

final class EmitirFacturaController
{
    public function __invoke(Orden $orden)
    {
        EmitirEcf::dispatch($orden);

        return response()->json(['mensaje' => 'La factura se está emitiendo.'], 202);
    }
}
```

### Emisión síncrona

Si de verdad necesitas emitir dentro de la petición web — un TPV donde el cliente espera el
comprobante impreso —, es aceptable, con dos condiciones: la llave de idempotencia sigue
siendo obligatoria, y **no** llames a `awaitTerminal()`.

```php
public function __invoke(Orden $orden, EfacClient $efac)
{
    $resultado = $efac->invoices()->emit($this->armar($orden), "orden-{$orden->id}");

    $orden->update(['encf' => $resultado->encf, 'qr_url' => $resultado->qrUrl]);

    if ($resultado->isQueued()) {
        ConfirmarEcf::dispatch($orden)->delay(now()->addSeconds(15));
    }

    return view('factura.imprimir', ['orden' => $orden, 'resultado' => $resultado]);
}
```

Un `202` aquí es normal y no impide imprimir: `qrUrl` y `codigoSeguridad` ya vienen en la
respuesta, y son lo que necesita la Representación Impresa.

---

## 21. Checklist de producción

**Configuración**

- [ ] `EFAC_CLIENT_ID` y `EFAC_CLIENT_SECRET` puestos, y correspondientes al ambiente
      correcto ([sección 16](#16-ambiente-dgii))
- [ ] `EFAC_CACHE_STORE` apunta a un store **compartido** (`redis`/`memcached`/`database`)
      si hay más de un servidor o worker
- [ ] `EFAC_TIMEOUT` >= 30 s
- [ ] El secreto está en la lista de censura de tu reportador de errores
- [ ] Un health check resuelve `EfacClient` para detectar credenciales faltantes al desplegar

**Emisión**

- [ ] La llave de idempotencia sale de un identificador **persistido** y estable
- [ ] El `encf` se guarda **antes** de cualquier otra cosa, tanto en `200` como en `202`
- [ ] La columna `encf` tiene índice único
- [ ] `awaitTerminal()` no aparece en ningún controlador ni middleware
- [ ] Los `202` disparan un seguimiento (job reprogramado o consulta periódica)

**Errores y reintentos**

- [ ] Los jobs tienen `$tries` y `backoff()`
- [ ] `ValidationException` y `InvalidInvoiceException` fallan el job, no lo reintentan
- [ ] Los tres `409` se distinguen por `$e->detail`
- [ ] `AuthException` alerta a operaciones
- [ ] "Secuencia e-NCF agotada" dispara una alerta a un humano
- [ ] `discrepancia === true` deja rastro en el log y llega a alguien

**Observabilidad**

- [ ] Cada emisión registra `encf`, llave, estado, `isQueued()` y `wasReplayed()`
- [ ] Hay alerta sobre jobs fallidos de emisión
- [ ] Hay un informe de facturas que llevan demasiado tiempo sin estado terminal

---

## 22. Alcance actual

Este SDK cubre **la ruta de emisión, la consulta de historial, las anulaciones y el archivo
fiscal**:

| Operación | Método |
|---|---|
| Emitir un e-CF | `invoices()->emit()` / `emitWithoutIdempotency()` |
| Consultar el estado | `invoices()->status()` |
| Esperar el veredicto | `invoices()->awaitTerminal()` |
| QR / Representación Impresa | `invoices()->qr()` |
| Facturas en cola (sin veredicto de DGII) | `invoices()->queued()` |
| Historial de e-CF emitidos | `invoices()->history()` |
| Anular (cancelar) un rango de e-NCF | `invoices()->void()` |
| Archivo fiscal: años, meses y documentos | `archive()->years()` / `archive()->months()` / `archive()->documents()` |
| Obtener el token | automático |

**Fuera de alcance por ahora** — la API los tiene, pero el SDK todavía no los envuelve;
mientras tanto están en la colección de Postman (`docs/api/efac-v1.postman_collection.json`)
y puedes llamarlos con `Http::` de Laravel usando el mismo token:

secuencias, certificado, directorio de contribuyentes, estado de DGII, configuración del
emisor, documentos y facturas recibidas, y aprobaciones comerciales.

Los tipos `43` y `47` no son representables en `EcfTipo` a propósito: están bloqueados por
una cuestión de QR con DGII, y dejarlos fuera del enum convierte "todavía no soportado" en
un error en tiempo de compilación en lugar de un `422` en tiempo de ejecución.

---

## 23. Referencia rápida

```php
use Efac\Laravel\Efac;
use Efac\Sdk\EfacClient;
use Efac\Sdk\Enum\EcfEstado;
use Efac\Sdk\Enum\EcfTipo;
use Efac\Sdk\Enum\TaxTreatment;
use Efac\Sdk\Invoice\Invoice;
use Efac\Sdk\Invoice\Item;
use Efac\Sdk\Invoice\ModifiedDocument;
use Efac\Sdk\Invoice\Withholding;

// ── Construir ──────────────────────────────────────────────────────────────
$factura = Invoice::of(EcfTipo::CreditoFiscal31)
    ->seller('101000001', 'ACME SRL', 'Av. Principal 1')
    ->buyer(rnc: '130000002', name: 'Cliente SA', email: 'cxp@cliente.do')
    ->addItem(Item::goods('Widget', qty: 2, unitPrice: 500.00, tax: TaxTreatment::Itbis18))
    ->addItem(Item::service('Instalación', qty: 1, unitPrice: 1500.00, tax: TaxTreatment::Itbis18))
    ->payment('credito', new DateTimeImmutable('2026-08-27'))
    ->issueDate(new DateTimeImmutable('2026-07-28'))
    ->build();

$factura->toWire();   // el array que se va a enviar, para depurar

// ── Emitir ─────────────────────────────────────────────────────────────────
$resultado = Efac::invoices()->emit($factura, "orden-{$orden->id}");   // fachada
$resultado = app(EfacClient::class)->invoices()->emit($factura, $clave); // inyección

$resultado->encf;             // E310000000001
$resultado->status;           // EcfEstado
$resultado->qrUrl;            // timbre para la RI
$resultado->qrImage;          // PNG data URI
$resultado->securityCode;
$resultado->trackId;
$resultado->isQueued();       // true si fue 202
$resultado->wasReplayed();    // true si el servidor repitió una respuesta
$resultado->statusUrl;        // cabecera Location

// ── Consultar ──────────────────────────────────────────────────────────────
$estado = Efac::invoices()->status($resultado->encf);
$estado->isTerminal();
$estado->local?->estado;      // EcfEstado
$estado->local?->enContingencia;
$estado->dgii?->disponible;
$estado->discrepancia;

// Solo en cola o CLI, nunca en una petición web:
$estado = Efac::invoices()->awaitTerminal($resultado->encf, timeoutSeconds: 60);

// ── Reimprimir ─────────────────────────────────────────────────────────────
$qr = Efac::invoices()->qr($resultado->encf);
$qr->qrUrl;                   // idéntico al de la emisión original
$qr->codigoSeguridad;
$qr->montoTotal;
```

**Excepciones** (todas extienden `Efac\Sdk\Exception\EfacException`):

```
InvalidInvoiceException   local, antes de la red    no reintentable
ValidationException       400 / 422                 no reintentable
AuthException             401 / 403                 no reintentable
NotFoundException         404                       no reintentable
ConflictException         409                       depende de $e->detail
DgiiUnavailableException  502                       reintentable
ServerException           500                       reintentable con cautela
TransportException        red                       reintentable (con la MISMA llave)
TimeoutException          awaitTerminal             re-consultar, nunca re-emitir
```

---

## Dónde seguir

| Tema | Dónde |
|---|---|
| Instalación rápida del bridge | [README de `g-efac/laravel`](../README.md) |
| El SDK sin Laravel | README de `g-efac/sdk` |
| Contrato HTTP completo | `docs/api/openapi-v1.json` |
| Operaciones fuera del alcance del SDK | `docs/api/efac-v1.postman_collection.json` |
| Política de versionado y congelación de `/v1` | `docs/API-VERSIONING-POLICY.md` |
