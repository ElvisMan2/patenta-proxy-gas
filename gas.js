const API_KEY = 'dY6CPHNonFvEP1p8Xri9mSuXIpsP9SwLKhLOhxTgttU';
const SPREADSHEET_ID = '1EZ4uxiLGOVkgVLzyX__3SVN7u_SUTTvKhEJaK2DWBoU';
const SHEET_ID = 0;

function doPost(e) {
  if (!e || !e.postData || !e.postData.contents) {
    return crearRespuesta({ ok: false, message: 'Solicitud inválida.' });
  }

  let datos;
  try {
    datos = JSON.parse(e.postData.contents);
  } catch (error) {
    return crearRespuesta({ ok: false, message: 'El cuerpo de la solicitud debe ser JSON válido.' });
  }

  if (!datos || typeof datos !== 'object' || Array.isArray(datos)) {
    return crearRespuesta({ ok: false, message: 'Solicitud inválida.' });
  }

  if (typeof API_KEY !== 'string' || API_KEY.length < 32 || API_KEY.indexOf('PEGA_AQUI_') === 0) {
    return crearRespuesta({ ok: false, message: 'Configura una API_KEY de al menos 32 caracteres.' });
  }
  if (typeof datos.token !== 'string' || datos.token !== API_KEY) {
    return crearRespuesta({ ok: false, message: 'No autorizado.' });
  }

  const campos = ['nombres', 'apellido_paterno', 'apellido_materno'];
  const registro = {};

  for (const campo of campos) {
    if (typeof datos[campo] !== 'string' || datos[campo].trim() === '') {
      return crearRespuesta({ ok: false, message: 'Completa todos los campos.' });
    }
    registro[campo] = datos[campo].trim();
  }

  const lock = LockService.getScriptLock();
  let lockAdquirido = false;

  try {
    lock.waitLock(15000);
    lockAdquirido = true;

    const spreadsheet = SpreadsheetApp.openById(SPREADSHEET_ID);
    const sheet = spreadsheet.getSheetById(SHEET_ID);

    if (!sheet) {
      throw new Error('No se encontró la pestaña con ID ' + SHEET_ID);
    }

    if (sheet.getLastRow() === 0) {
      sheet.appendRow(['Fecha', 'Nombres', 'Apellido paterno', 'Apellido materno']);
    }

    sheet.appendRow([
      new Date(),
      protegerTextoDeHoja(registro.nombres),
      protegerTextoDeHoja(registro.apellido_paterno),
      protegerTextoDeHoja(registro.apellido_materno)
    ]);

    return crearRespuesta({
      ok: true,
      message: 'Registro guardado correctamente.'
    });
  } catch (error) {
    console.error('Error al guardar el registro: ' + error.message);
    return crearRespuesta({ ok: false, message: 'No se pudo guardar el registro.' });
  } finally {
    if (lockAdquirido) {
      lock.releaseLock();
    }
  }
}

function protegerTextoDeHoja(valor) {
  return /^[=+\-@]/.test(valor) ? "'" + valor : valor;
}

function crearRespuesta(datos) {
  return ContentService
    .createTextOutput(JSON.stringify(datos))
    .setMimeType(ContentService.MimeType.JSON);
}
