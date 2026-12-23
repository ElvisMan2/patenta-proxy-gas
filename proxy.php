add_action('rest_api_init', 'patenta_proxy_registrar_ruta');

function patenta_proxy_registrar_ruta() {
    register_rest_route('patenta/v1', '/registro', [
        'methods'             => 'POST',
        'callback'            => 'patenta_proxy_recibir_registro',
        'permission_callback' => '__return_true',
    ]);
}

function patenta_proxy_recibir_registro(WP_REST_Request $request) {
    $datos = $request->get_json_params();

    if (!is_array($datos)) {
        return new WP_Error(
            'patenta_json_invalido',
            'El cuerpo de la solicitud debe ser JSON válido.',
            ['status' => 400]
        );
    }

    $campos = ['nombres', 'apellido_paterno', 'apellido_materno'];
    $registro = [];

    foreach ($campos as $campo) {
        if (!isset($datos[$campo]) || !is_string($datos[$campo])) {
            return new WP_Error(
                'patenta_campos_requeridos',
                'Completa todos los campos.',
                ['status' => 400]
            );
        }

        $registro[$campo] = sanitize_text_field($datos[$campo]);

        if ($registro[$campo] === '') {
            return new WP_Error(
                'patenta_campos_requeridos',
                'Completa todos los campos.',
                ['status' => 400]
            );
        }
    }

    $gas_url = 'https://script.google.com/macros/s/AKfycbxseBbIPF1VxJrwjMHuJBuP7dKpTnzv2TKKiD8npSeIbpDekU1dLaKLZfUKV3qcQmy4/exec';
    $gas_api_key = 'dY6CPHNonFvEP1p8Xri9mSuXIpsP9SwLKhLOhxTgttU';

    if (
        strlen($gas_api_key) < 32 ||
        strpos($gas_api_key, 'PEGA_AQUI_') === 0
    ) {
        return new WP_Error(
            'patenta_gas_sin_configurar',
            'Configura la misma API_KEY de al menos 32 caracteres en el proxy y en GAS.',
            ['status' => 500]
        );
    }

    $respuesta = wp_remote_post($gas_url, [
        'headers'     => ['Content-Type' => 'application/json'],
        'body'        => wp_json_encode(array_merge($registro, ['token' => $gas_api_key])),
        'timeout'     => 20,
        'redirection' => 0,
    ]);

    if (is_wp_error($respuesta)) {
        return new WP_Error(
            'patenta_error_conexion_gas',
            'No se pudo conectar con Google Apps Script.',
            ['status' => 502]
        );
    }

    $codigo_http = wp_remote_retrieve_response_code($respuesta);

    if (in_array($codigo_http, [301, 302, 303, 307, 308], true)) {
        $location = wp_remote_retrieve_header($respuesta, 'location');
        $location_parts = is_string($location) ? wp_parse_url($location) : false;

        if (
            !is_array($location_parts) ||
            ($location_parts['scheme'] ?? '') !== 'https' ||
            strtolower($location_parts['host'] ?? '') !== 'script.googleusercontent.com'
        ) {
            return new WP_Error(
                'patenta_redireccion_gas_invalida',
                'GAS devolvió una redirección no válida.',
                ['status' => 502]
            );
        }

        $respuesta = wp_remote_get($location, [
            'timeout'     => 20,
            'redirection' => 5,
        ]);

        if (is_wp_error($respuesta)) {
            return new WP_Error(
                'patenta_error_respuesta_gas',
                'No se pudo obtener la respuesta de Google Apps Script.',
                ['status' => 502]
            );
        }
    }

    $gas_body = wp_remote_retrieve_body($respuesta);
    $codigo_http = wp_remote_retrieve_response_code($respuesta);
    $gas_resultado = json_decode($gas_body, true);

    if ($codigo_http < 200 || $codigo_http >= 300) {
        $mensaje = is_array($gas_resultado) && !empty($gas_resultado['message'])
            ? sanitize_text_field($gas_resultado['message'])
            : 'GAS respondió con HTTP ' . $codigo_http . '. Verifica el acceso del despliegue.';

        return new WP_Error(
            'patenta_error_gas',
            $mensaje,
            ['status' => 502]
        );
    }

    if (!is_array($gas_resultado)) {
        return new WP_Error(
            'patenta_respuesta_gas_invalida',
            'GAS no devolvió JSON válido. Verifica la URL /exec y que el despliegue permita acceso a cualquier persona.',
            ['status' => 502]
        );
    }

    if (empty($gas_resultado['ok'])) {
        $mensaje = !empty($gas_resultado['message'])
            ? sanitize_text_field($gas_resultado['message'])
            : 'Google Apps Script no pudo guardar el registro.';

        return new WP_Error(
            'patenta_error_gas',
            $mensaje,
            ['status' => 502]
        );
    }

    return new WP_REST_Response([
        'ok'      => true,
        'message' => $gas_resultado['message'] ?? 'Registro guardado correctamente.',
        'data'    => $registro,
    ], 200);
}
