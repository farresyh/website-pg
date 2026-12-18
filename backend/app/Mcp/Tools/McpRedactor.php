<?php

namespace App\Mcp\Tools;

use App\Support\ContactMask;

/**
 * ADR-155 decisions 9 and 10, as the last step of every tool: whatever a
 * service returns, contact leaves masked and secrets, game logins, bank
 * details and customer-written text never leave. Keys are matched by name,
 * at any depth, so a field a service adds later is caught too.
 */
final class McpRedactor
{
    /** Dropped outright. */
    private const DROP = '/(password|secret|token|api_?key|api_config|credential|mfa_|recovery|bank|account_?no|account_number|kyc|ic_number|identity|customer_name|^name_on|note|message_body|chat|draft|remark|player_id|server_id|zone_id)/i';

    private const EMAIL = '/email/i';

    private const PHONE = '/(phone|msisdn|whatsapp)/i';

    public static function clean(mixed $value, ?string $key = null): mixed
    {
        if (is_array($value)) {
            $out = [];
            foreach ($value as $k => $v) {
                if (is_string($k) && preg_match(self::DROP, $k)) {
                    continue;
                }
                $out[$k] = self::clean($v, is_string($k) ? $k : $key);
            }

            return $out;
        }

        if (is_object($value)) {
            return self::clean(json_decode(json_encode($value), true), $key);
        }

        if (is_string($value) && $key !== null) {
            if (preg_match(self::EMAIL, $key)) {
                return ContactMask::email($value);
            }
            if (preg_match(self::PHONE, $key)) {
                return ContactMask::phone($value);
            }
        }

        return $value;
    }
}
