<?php

namespace App\Services\Fides;

final class LogonDiagnostic
{
    /** Never retain raw provider text. Unknown text is not assumed to be harmless. */
    public static function describe(#[\SensitiveParameter] ?string $description): array
    {
        $description = $description === null ? '' : trim($description);
        $result = [
            'description_present' => $description !== '',
            'description' => $description === '' ? null : '[redacted]',
            'description_class' => 'absent',
            'description_visibility' => 'absent',
        ];
        if ($description === '') {
            return $result;
        }

        $result['description_class'] = 'unclassified';
        $result['description_visibility'] = 'blocked_unclassified';
        // Reject controls, terminal escapes, markup, Unicode lookalikes and oversized input.
        if (strlen($description) > 40 || preg_match('/[^\x20-\x7E]/', $description)) {
            $result['description_visibility'] = 'blocked_format';

            return $result;
        }
        $text = strtolower(preg_replace('/ +/', ' ', $description));
        // Even a technical word may coincide with a configured private identifier.
        foreach (['caller', 'user', 'sender'] as $field) {
            $identifier = strtolower(trim((string) config('fides.'.$field)));
            if ($identifier !== '' && str_contains($text, $identifier)) {
                $result['description_class'] = 'sensitive';
                $result['description_visibility'] = 'blocked_identifier';

                return $result;
            }
        }

        // Positive grammar, not a PII denylist: names, tokens, emails, numbers and arbitrary
        // prose never pass just because a sensitive-data regex failed to recognize them.
        $subject = '(?:utente|chiamante|sender|intermediario|subagente|profilo|servizio|transazione|codice chiamante|codice utente|codice sender)';
        $state = '(?:non abilitat[oa]|non autorizzat[oa]|non valid[oa]|non trovat[oa]|inesistente|mancante|obbligatori[oa])';
        $safe = null;
        if (preg_match('/\A'.$subject.' '.$state.'[.!]?\z/D', $text)
            || in_array($text, ['password errata', 'password non valida', 'operazione non autorizzata', 'accesso negato', 'autenticazione fallita', 'invalid user', 'invalid sender', 'access denied', 'unauthorized', 'authentication failed'], true)) {
            $safe = $text;
            $result['description_class'] = 'technical';
        } elseif (preg_match('/\A('.$subject.') .+ ('.$state.')[.!]?\z/D', $text, $match)) {
            // Only fixed grammar fragments survive; the entire variable part is discarded.
            $safe = $match[1].' [redacted] '.$match[2];
            $result['description_class'] = 'technical_with_redactions';
        }
        if ($safe === null) {
            return $result;
        }

        // APP_DEBUG alone never authorizes disclosure; web and production stay closed.
        $visible = PHP_SAPI === 'cli' && app()->runningInConsole() && app()->environment('local')
            && config('fides.local_diagnostics') === true;
        $result['description_visibility'] = $visible ? 'local_cli' : 'disabled';
        if ($visible) {
            $result['description'] = $safe;
        }

        return $result;
    }
}
