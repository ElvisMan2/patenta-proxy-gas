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

    return new WP_REST_Response([
        'ok'      => true,
        'message' => 'Solicitud recibida correctamente. No se guardaron datos.',
        'data'    => $registro,
    ], 200);
}
