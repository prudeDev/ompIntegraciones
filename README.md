# Integraciones (ompIntegraciones)

Plugin genérico para **OMP 3.3** que conecta OMP con servicios externos:

- **Crossref:** depósito de DOI de libros y capítulos (esquema 5.x), Crossmark y Cited-by.
- **ORCID:** autorización del autor por OAuth (ORCID autenticado).
- **Similarity Check:** envío del PDF a iThenticate y consulta del reporte.

No tiene pantallas dentro de OMP: se opera desde el backoffice de ECORFAN por la
API REST, con el token de un **Gestor de la editorial**. Cada servicio es un
módulo independiente: si uno falla, los demás siguen funcionando.

> **Estado:** esqueleto. Disponibles el estado del plugin y la configuración de
> cada servicio. Los módulos Crossref, ORCID y Similarity Check se agregan en
> las siguientes versiones.

## Identificación

| Dato | Valor |
|------|-------|
| Nombre visible | Integraciones |
| Nombre técnico | `integracionesplugin` |
| Carpeta | `plugins/generic/integraciones` |
| Categoría | Genérico (generic) |
| Clase | `IntegracionesPlugin` |

---

## Instalación

1. **Requisitos:** OMP **3.3.x**, PHP con `openssl`.
2. **`api_key_secret`** en `config.inc.php`, sección `[security]`. Es
   obligatorio: además de los tokens de API, se usa para cifrar las
   credenciales de los servicios.
   ```ini
   [security]
   api_key_secret = "una-cadena-larga-y-aleatoria"
   ```
   > ⚠️ Si cambias este valor, las credenciales guardadas dejan de poder leerse
   > y hay que volver a capturarlas.
3. **Copia** esta carpeta a `plugins/generic/integraciones` (el nombre de la
   carpeta debe ser `integraciones`).
4. **Registra la versión** desde la raíz de OMP:
   ```bash
   php lib/pkp/tools/installPluginVersion.php plugins/generic/integraciones/version.xml
   ```
5. **Habilítalo** en la editorial: *Ajustes → Sitio web → Plugins → Plugins
   genéricos → "Integraciones"*.
6. **Tablas:** se crean al instalar el plugin. Si no existen, se crean solas en
   la primera llamada a `GET /submissions/integraciones/status`.

Verificación:

```bash
curl -H "Authorization: Bearer <TOKEN>" \
  "http://<host>/index.php/<editorial>/api/v1/submissions/integraciones/status"
```

| Síntoma | Causa probable |
|---------|----------------|
| `404 endpointNotFound` | Plugin no habilitado en esa editorial, o falta `<class>` en `version.xml` |
| `403` | Falta `Authorization: Bearer`, o el usuario no es Gestor |
| `secretsReady: false` | Falta `api_key_secret` en `config.inc.php` |
| `500` al guardar credenciales | Falta `api_key_secret` |

---

## Endpoints

Base: `/index.php/<editorial>/api/v1/submissions/integraciones`

Las rutas cuelgan del recurso `submissions` porque en OMP 3.3 un plugin no puede
crear un recurso nuevo de la API.

### Estado del plugin

`GET /submissions/integraciones/status`

```json
{
  "plugin": "integraciones",
  "version": "0.1.0.0",
  "secretsReady": true,
  "services": {
    "crossref":   { "configured": false, "mode": "test" },
    "orcid":      { "configured": false, "mode": "sandbox" },
    "similarity": { "configured": false, "mode": null }
  }
}
```

### Configuración de un servicio

`GET /submissions/integraciones/{servicio}/config`
`PUT /submissions/integraciones/{servicio}/config`

`{servicio}`: `crossref`, `orcid` o `similarity`.

El `PUT` acepta cualquier subconjunto de campos; `null` o `""` borra un campo.
Los campos secretos se guardan cifrados y **nunca se devuelven**: la respuesta
solo indica si están capturados (`secretsSet`).

| Servicio | Campo | Tipo | Obligatorio |
|----------|-------|------|-------------|
| `crossref` | `mode` | `test` \| `production` (por defecto `test`) | |
| | `username` | texto | ✔ |
| | `password` | secreto | ✔ |
| | `depositorName` | texto | ✔ |
| | `depositorEmail` | correo | ✔ |
| | `crossmarkPolicyDoi` | DOI de la página de política de Crossmark | |
| `orcid` | `mode` | `sandbox` \| `production` (por defecto `sandbox`) | |
| | `clientId` | texto | ✔ |
| | `clientSecret` | secreto | ✔ |
| `similarity` | `apiUrl` | URL `https://` de la instancia de iThenticate | ✔ |
| | `apiKey` | secreto | ✔ |

Ejemplo:

```bash
curl -X PUT -H "Authorization: Bearer <TOKEN>" -H "Content-Type: application/json" \
  -d '{"mode":"test","username":"usuario","password":"clave","depositorName":"ECORFAN","depositorEmail":"doi@ejemplo.org"}' \
  "http://<host>/index.php/<editorial>/api/v1/submissions/integraciones/crossref/config"
```

```json
{
  "service": "crossref",
  "configured": true,
  "values": {
    "mode": "test",
    "username": "usuario",
    "depositorName": "ECORFAN",
    "depositorEmail": "doi@ejemplo.org",
    "crossmarkPolicyDoi": null
  },
  "secretsSet": { "password": true }
}
```

Errores de validación (`400`):

```json
{ "depositorEmail": ["Debe ser un correo electrónico válido."] }
```

---

### Módulos

Todas las rutas cuelgan de `/api/v1/submissions/integraciones` y requieren rol de administrador de la editorial.

| Método | Ruta | Qué hace |
|---|---|---|
| GET | `/envios?service=&status=&count=&offset=` | Lista de envíos a los servicios |
| GET | `/envios/{envioId}` | Un envío con su bitácora |
| GET | `/crossref/books/{submissionId}/xml` | XML de depósito (Crossref 5.5.0) sin enviarlo; `?format=json` agrega advertencias. Sin DOI responde `409` (`noBookDoi`), igual que el depósito |
| POST | `/crossref/books/{submissionId}/deposit` | Deposita el libro y sus capítulos (202). Cada DOI se registra con la URL de su PDF (formato digital del libro y URL del capítulo); si falta alguna responde `409` (`noPdfUrl`) con la lista en `detail` |
| GET | `/crossref/books/{submissionId}/status` | Resultado del último depósito; `?log=1` agrega bitácora |
| GET | `/crossref/citedby?doi=&fresh=1` | Obras que citan el DOI (caché 24 h) |
| POST | `/orcid/authors/{authorId}/request` | Envía al autor el enlace de autorización ORCID; `{"send": false}` solo devuelve el enlace |
| GET | `/orcid/authors/{authorId}/status` | Estado de la autorización ORCID |
| POST | `/similarity/books/{submissionId}/check` | Envía el PDF a iThenticate (opcional `submissionFileId`, `chapterId`) |
| GET | `/similarity/books/{submissionId}/report` | Porcentaje de similitud; `?viewer=1` agrega enlace al reporte |

Página pública: `/index.php/<editorial>/integraciones/orcidCallback` (regreso de ORCID).

Tarea programada (`scheduledTasks.xml`, cada hora vía Acron o cron): sigue los depósitos de Crossref y los reportes de Similarity Check pendientes, y actualiza el caché de Cited-by de los libros con depósito aceptado (cada libro como máximo una vez al día, hasta 50 consultas por ejecución). Así el tema público muestra las citas sin que el backoffice las pida.

Propiedades nuevas en el esquema: autor `rorId`, `creditRoles`, `orcidAuthenticated`; publicación `funders`, `crossmarkUpdates`.

## Estructura

```
integraciones/
├── IntegracionesPlugin.inc.php        registro y rutas
├── index.php
├── version.xml
├── api/v1/
│   └── IntegracionesConfigController.inc.php
├── classes/
│   ├── IntegracionesConfig.inc.php        ajustes por servicio
│   ├── IntegracionesSchemaMigration.inc.php
│   └── lib/                               librería común
│       ├── IntegracionesApiResponse.inc.php
│       ├── IntegracionesDoi.inc.php
│       ├── IntegracionesHttpClient.inc.php
│       └── IntegracionesSecrets.inc.php
└── locale/ (es_ES, en_US)
```

### Tablas

| Tabla | Guarda |
|-------|--------|
| `integraciones_envios` | Cada envío a un servicio: objeto, estado, identificador externo |
| `integraciones_bitacora` | Petición y respuesta resumidas de cada llamada |
| `integraciones_orcid_tokens` | ORCID autenticados y su token (cifrado) |

### Librería común

Las clases de `classes/lib` se copian a los demás plugins de ECORFAN, cada una
con el prefijo de su plugin. Dos plugins nunca deben declarar la misma clase:
PHP falla si se cargan juntos en la misma petición.

---

## Notas y límites

- **Versión:** solo OMP 3.3.x.
- **Ambientes:** Crossref arranca en `test` (`test.crossref.org`) y ORCID en
  `sandbox`. Cámbialos a producción solo después de probar.

## Autor y licencia

- **Autor:** David Prudencio
- **Copyright:** © 2026 VLIM
- **Licencia:** GNU General Public License v3 (GPLv3). Texto completo: <https://www.gnu.org/licenses/gpl-3.0.html>.
