<?php

namespace App\Services;

use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;

/**
 * Verificación de Google reCAPTCHA (v2, casilla "No soy un robot").
 * La llave secreta viene solo de RECAPTCHA_SECRET_KEY (config services.recaptcha.secret).
 * En local y en pruebas no se verifica.
 */
class Recaptcha
{
    public const MENSAJE = 'La verificación "No soy un robot" falló o expiró. Márcala de nuevo e intenta otra vez.';

    public static function seOmite(): bool
    {
        return app()->environment(['local', 'testing']);
    }

    public static function valido(?string $token, ?string $ip = null): bool
    {
        if (self::seOmite()) {
            return true;
        }
        if (empty($token)) {
            return false;
        }

        $secreto = config('services.recaptcha.secret');
        if (empty($secreto)) {
            // Sin llave configurada no se deja pasar a nadie: mejor un aviso claro que un login sin protección
            Log::error('Recaptcha: falta RECAPTCHA_SECRET_KEY.');
            return false;
        }

        try {
            $resp = Http::asForm()->timeout(10)->post('https://www.google.com/recaptcha/api/siteverify', array_filter([
                'secret' => $secreto,
                'response' => $token,
                'remoteip' => $ip,
            ]));
            return (bool) ($resp->json('success') ?? false);
        } catch (\Throwable $e) {
            Log::warning('Recaptcha: no se pudo verificar: ' . $e->getMessage());
            return false;
        }
    }
}
