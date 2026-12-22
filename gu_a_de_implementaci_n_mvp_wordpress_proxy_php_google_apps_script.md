# Guía de Implementación MVP: Formulario Seguro con WordPress, Proxy PHP y Google Apps Script

Esta guía detalla cómo implementar un Producto Mínimo Viable (MVP) para recibir datos y un archivo adjunto desde un **Widget HTML de Elementor**, validarlos de forma segura mediante un **Proxy en WordPress (`functions.php`)**, guardar el archivo en **Google Drive** y registrar la fila en **Google Sheets** usando **Google Apps Script (GAS)**.

---

## Arquitectura del Flujo

```text
[Usuario / Widget HTML Elementor]
        │  POST (FormData: campos + archivo + honeypot)
        ▼
[WordPress REST API Proxy (functions.php)]
        │  1. Valida Honeypot
        │  2. Aplica Rate Limiting por IP
        │  3. Valida peso y tipo MIME real del archivo
        │  4. Convierte archivo a Base64 y sanitiza texto
        │  5. Inyecta API_KEY secreta (oculta al usuario)
        │  POST (JSON)
        ▼
[Google Apps Script (Web App)]
        │  1. Verifica API_KEY contra PropertiesService
        │  2. Decodifica Base64 y guarda archivo en Google Drive
        │  3. Registra fecha, datos y enlace del archivo en Google Sheets
        ▼
[Respuesta JSON limpia al Frontend]
```

---

## Requisitos Previos

Antes de empezar, prepara los siguientes datos:

1. **Una Hoja de Cálculo de Google (Google Sheets):**
   * Crea una pestaña llamada `Registros`.
   * Agrega encabezados en la fila 1: `Fecha` | `Nombre` | `Correo` | `Enlace Archivo`.
2. **Una Carpeta en Google Drive:**
   * Crea una carpeta donde se guardarán los archivos subidos.
   * Copia el **ID de la carpeta** desde la URL (el texto después de `/folders/`).
3. **Una Clave Secreta (`API_KEY`):**
   * Genera una cadena larga y aleatoria (ejemplo: `wp_gas_9f8a7b6c5d4e3f2a1b0c9d8e7f6a5b4c`). La usarás tanto en GAS como en WordPress.

---

## Paso 1: Código de Google Apps Script (GAS)

1. Abre tu Google Sheet y ve a **Extensiones → Apps Script**.
2. Borra el contenido por defecto y pega el siguiente código en `Código.gs`:

```javascript
/**
 * Endpoint POST para recibir registros y archivos desde el Proxy de WordPress.
 */
function doPost(e) {
  const lock = LockService.getScriptLock();
  // Esperar hasta 15 segundos para evitar colisiones si llegan dos envíos a la vez
  lock.waitLock(15000);

  try {
    const data = JSON.parse(e.postData.contents);
    const props = PropertiesService.getScriptProperties();
    const apiKeyGuardada = props.getProperty('API_KEY');

    // 1. Validar token secreto
    if (!data.token || data.token !== apiKeyGuardada) {
      return crearRespuestaJSON({ ok: false, error: 'No autorizado' });
    }

    // 2. Guardar archivo en Google Drive (si viene incluido)
    let urlArchivo = 'Sin archivo';
    if (data.archivo && data.archivo.base64) {
      const folderId = props.getProperty('FOLDER_ID');
      const carpeta = DriveApp.getFolderById(folderId);
      const bytes = Utilities.base64Decode(data.archivo.base64);
      const blob = Utilities.newBlob(bytes, data.archivo.mimeType, data.archivo.nombre);
      const archivoGuardado = carpeta.createFile(blob);
      urlArchivo = archivoGuardado.getUrl();
    }

    // 3. Registrar fila en Google Sheets
    const ss = SpreadsheetApp.getActiveSpreadsheet();
    const hoja = ss.getSheetByName('Registros');
    if (!hoja) {
      throw new Error('No se encontró la hoja "Registros"');
    }

    hoja.appendRow([
      new Date(),
      data.nombre || '',
      data.correo || '',
      urlArchivo
    ]);

    return crearRespuestaJSON({
      ok: true,
      mensaje: 'Registro guardado correctamente',
      archivoUrl: urlArchivo
    });

  } catch (err) {
    return crearRespuestaJSON({ ok: false, error: err.message });
  } finally {
    lock.releaseLock();
  }
}

function crearRespuestaJSON(objeto) {
  return ContentService
    .createTextOutput(JSON.stringify(objeto))
    .setMimeType(ContentService.MimeType.JSON);
}
```

### Configuración de Propiedades y Despliegue en GAS
1. Ve a **Configuración del proyecto** (ícono de engranaje a la izquierda) → **Propiedades de la secuencia de comandos** y agrega dos propiedades:
   * `API_KEY` → Tu clave secreta.
   * `FOLDER_ID` → El ID de tu carpeta de Google Drive.
2. Haz clic en **Implementar → Nueva implementación**.
3. Selecciona tipo **Aplicación web**:
   * **Ejecutar como:** Yo (tu cuenta).
   * **Quién tiene acceso:** Cualquier persona.
4. Autoriza los permisos (Sheets y Drive) y **copia la URL de la aplicación web** (termina en `/exec`).

---

## Paso 2: Proxy Seguro en WordPress (`functions.php`)

Agrega el siguiente código en el archivo `functions.php` de tu tema hijo (o usando un plugin de fragmentos como **WPCode** / **Code Snippets**).

> **Nota:** Reemplaza `URL_DE_TU_WEB_APP_GAS` y `TU_CLAVE_SECRETA_AQUI` con tus valores reales.

```php
<?php
/**
 * Proxy REST API para conectar Elementor con Google Apps Script de forma segura.
 * Endpoint resultante: POST /wp-json/mvp-proxy/v1/registrar
 */
add_action('rest_api_init', function () {
    register_rest_route('mvp-proxy/v1', '/registrar', [
        'methods'             => 'POST',
        'callback'            => 'mvp_proxy_enviar_a_gas',
        'permission_callback' => '__return_true',
    ]);
});

function mvp_proxy_enviar_a_gas(WP_REST_Request $request) {
    $datos    = $request->get_params();
    $archivos = $request->get_file_params();

    // 1. Validación de Honeypot (campo trampa oculto)
    if (!empty($datos['website_hp'])) {
        // Respondemos éxito falso para despistar al bot sin consumir cuota de Google
        return new WP_REST_Response(['ok' => true, 'mensaje' => 'Recibido'], 200);
    }

    // 2. Rate Limiting básico por IP (máximo 5 envíos cada 10 minutos)
    $ip = $_SERVER['REMOTE_ADDR'] ?? '0.0.0.0';
    $transient_key = 'mvp_gas_limit_' . md5($ip);
    $intentos = (int) get_transient($transient_key);

    if ($intentos >= 5) {
        return new WP_Error(
            'limite_excedido',
            'Has realizado demasiados envíos. Intenta nuevamente en 10 minutos.',
            ['status' => 429]
        );
    }
    set_transient($transient_key, $intentos + 1, 10 * MINUTE_IN_SECONDS);

    // 3. Sanitización y validación de campos obligatorios
    $nombre = sanitize_text_field($datos['nombre'] ?? '');
    $correo = sanitize_email($datos['correo'] ?? '');

    if (empty($nombre) || !is_email($correo)) {
        return new WP_Error(
            'datos_invalidos',
            'Por favor ingresa un nombre y un correo electrónico válidos.',
            ['status' => 400]
        );
    }

    // 4. Armar payload base con el token secreto
    $payload = [
        'token'  => 'TU_CLAVE_SECRETA_AQUI',
        'nombre' => $nombre,
        'correo' => $correo,
    ];

    // 5. Validación y codificación del archivo adjunto (opcional u obligatorio según tu caso)
    if (!empty($archivos['archivo']) && $archivos['archivo']['error'] !== UPLOAD_ERR_NO_FILE) {
        $file = $archivos['archivo'];

        if ($file['error'] !== UPLOAD_ERR_OK) {
            return new WP_Error('error_subida', 'Error al recibir el archivo en el servidor.', ['status' => 400]);
        }

        // Límite de tamaño: 5 MB
        $max_size = 5 * 1024 * 1024;
        if ($file['size'] > $max_size) {
            return new WP_Error('archivo_grande', 'El archivo supera el límite permitido de 5 MB.', ['status' => 400]);
        }

        // Validar tipo MIME real del archivo (no solo la extensión)
        $tipo_real = mime_content_type($file['tmp_name']);
        $tipos_permitidos = ['application/pdf', 'image/jpeg', 'image/png'];
        if (!in_array($tipo_real, $tipos_permitidos, true)) {
            return new WP_Error('tipo_no_permitido', 'Solo se permiten archivos PDF, JPG o PNG.', ['status' => 400]);
        }

        // Convertir a Base64 para enviarlo en el JSON hacia GAS
        $contenido = file_get_contents($file['tmp_name']);
        $payload['archivo'] = [
            'nombre'   => sanitize_file_name($file['name']),
            'mimeType' => $tipo_real,
            'base64'   => base64_encode($contenido),
        ];
    }

    // 6. Enviar petición POST de servidor a servidor hacia Google Apps Script
    $url_gas = 'URL_DE_TU_WEB_APP_GAS';
    $respuesta = wp_remote_post($url_gas, [
        'headers' => ['Content-Type' => 'application/json'],
        'body'    => wp_json_encode($payload),
        'timeout' => 30, // Timeout amplio para permitir la subida a Drive
    ]);

    if (is_wp_error($respuesta)) {
        return new WP_Error('error_conexion', 'No se pudo conectar con el servicio de registro.', ['status' => 500]);
    }

    $body = json_decode(wp_remote_retrieve_body($respuesta), true);
    if (empty($body['ok'])) {
        return new WP_Error('error_gas', $body['error'] ?? 'Error al procesar el registro.', ['status' => 500]);
    }

    return new WP_REST_Response([
        'ok'      => true,
        'mensaje' => 'Registro guardado con éxito.',
    ], 200);
}
```

---

## Paso 3: Widget HTML en Elementor

Arrastra un **Widget HTML** a tu página de Elementor y pega el siguiente bloque. Incluye el formulario, el campo *honeypot* oculto, estilos básicos y el envío mediante `FormData`.

```html
<style>
  .mvp-form {
    max-width: 480px;
    display: flex;
    flex-direction: column;
    gap: 14px;
    font-family: inherit;
  }
  .mvp-form label {
    font-weight: 600;
    font-size: 14px;
    display: block;
    margin-bottom: 4px;
  }
  .mvp-form input[type="text"],
  .mvp-form input[type="email"],
  .mvp-form input[type="file"] {
    width: 100%;
    padding: 10px;
    border: 1px solid #ccc;
    border-radius: 6px;
    box-sizing: border-box;
  }
  .mvp-hp {
    position: absolute;
    left: -9999px;
    opacity: 0;
    pointer-events: none;
  }
  .mvp-btn {
    padding: 12px 18px;
    background-color: #1a73e8;
    color: #fff;
    border: none;
    border-radius: 6px;
    font-weight: 600;
    cursor: pointer;
  }
  .mvp-btn:disabled {
    background-color: #9bbcf0;
    cursor: not-allowed;
  }
  .mvp-msg {
    font-size: 14px;
    padding: 10px;
    border-radius: 6px;
    display: none;
  }
  .mvp-msg.ok { display: block; background: #e6f4ea; color: #137333; }
  .mvp-msg.err { display: block; background: #fce8e6; color: #c5221f; }
</style>

<form id="mvpForm" class="mvp-form" enctype="multipart/form-data">
  <div>
    <label for="mvp_nombre">Nombre completo *</label>
    <input type="text" id="mvp_nombre" name="nombre" required placeholder="Tu nombre">
  </div>

  <div>
    <label for="mvp_correo">Correo electrónico *</label>
    <input type="email" id="mvp_correo" name="correo" required placeholder="tu@correo.com">
  </div>

  <div>
    <label for="mvp_archivo">Adjuntar documento (PDF, JPG o PNG - Máx. 5 MB)</label>
    <input type="file" id="mvp_archivo" name="archivo" accept=".pdf,.jpg,.jpeg,.png">
  </div>

  <!-- Campo Honeypot (invisible para humanos) -->
  <div class="mvp-hp" aria-hidden="true">
    <label for="website_hp">Dejar vacío</label>
    <input type="text" id="website_hp" name="website_hp" tabindex="-1" autocomplete="off">
  </div>

  <button type="submit" id="mvpBtn" class="mvp-btn">Enviar registro</button>
  <div id="mvpMsg" class="mvp-msg"></div>
</form>

<script>
  document.getElementById('mvpForm').addEventListener('submit', async function (e) {
    e.preventDefault();

    const form = e.target;
    const btn = document.getElementById('mvpBtn');
    const msg = document.getElementById('mvpMsg');
    const fileInput = document.getElementById('mvp_archivo');

    // Validación rápida de peso en el cliente (5 MB)
    if (fileInput.files.length > 0 && fileInput.files[0].size > 5 * 1024 * 1024) {
      msg.className = 'mvp-msg err';
      msg.textContent = 'El archivo supera los 5 MB permitidos.';
      return;
    }

    btn.disabled = true;
    btn.textContent = 'Enviando...';
    msg.className = 'mvp-msg';
    msg.textContent = '';

    try {
      const formData = new FormData(form);

      // Llamada al proxy en tu propio dominio (sin errores de CORS)
      const response = await fetch('/wp-json/mvp-proxy/v1/registrar', {
        method: 'POST',
        body: formData
      });

      const result = await response.json();

      if (!response.ok || !result.ok) {
        throw new Error(result.message || result.error || 'Ocurrió un error al enviar.');
      }

      msg.className = 'mvp-msg ok';
      msg.textContent = result.mensaje || 'Registro completado con éxito.';
      form.reset();
    } catch (error) {
      msg.className = 'mvp-msg err';
      msg.textContent = error.message;
    } finally {
      btn.disabled = false;
      btn.textContent = 'Enviar registro';
    }
  });
</script>
```

---

## Checklist de Pruebas y Producción

- [ ] **Permisos de PHP:** Verifica en tu hosting que `upload_max_filesize` y `post_max_size` sean de al menos `10M`.
- [ ] **Prueba de Honeypot:** Rellena el campo `website_hp` desde la consola del navegador y envía; debe responder éxito pero **no** crear ninguna fila en Google Sheets.
- [ ] **Prueba de archivo inválido:** Intenta subir un `.txt` o un `.exe` renombrado a `.pdf`; el proxy debe rechazarlo con error `400`.
- [ ] **Prueba de Rate Limit:** Envía 6 veces seguidas desde la misma IP; el 6.º intento debe devolver error `429`.
- [ ] **Caché de WordPress:** Asegúrate de que tu plugin de caché (WP Rocket, LiteSpeed, Cloudflare) **no** cachee las rutas `/wp-json/mvp-proxy/*`.