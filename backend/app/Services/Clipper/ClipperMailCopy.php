<?php

namespace App\Services\Clipper;

/**
 * ADR-148 S8: PekanClip emails in the clipper's language (ms, id, en). Plain arrays, no i18n
 * library (none exists in the codebase). An unknown language falls back to English.
 */
final class ClipperMailCopy
{
    private const SET_PASSWORD = [
        'ms' => [
            'welcome_subject' => 'Sahkan email anda untuk PekanClip',
            'reset_subject' => 'Tetapkan semula kata laluan PekanClip',
            'welcome_heading' => 'Selamat datang ke PekanClip',
            'reset_heading' => 'Tetapkan semula kata laluan',
            'greeting' => 'Hai',
            'welcome_body' => 'Tetapkan kata laluan anda untuk mengesahkan email ini dan mula menggunakan akaun PekanClip.',
            'reset_body' => 'Kami terima permintaan untuk menetapkan semula kata laluan akaun PekanClip anda.',
            'button' => 'Tetapkan kata laluan',
            'expiry' => 'Pautan ini sah selama 24 jam dan boleh digunakan sekali sahaja.',
            'ignore' => 'Jika anda tidak membuat permintaan ini, abaikan email ini.',
        ],
        'id' => [
            'welcome_subject' => 'Verifikasi email Anda untuk PekanClip',
            'reset_subject' => 'Atur ulang kata sandi PekanClip',
            'welcome_heading' => 'Selamat datang di PekanClip',
            'reset_heading' => 'Atur ulang kata sandi',
            'greeting' => 'Hai',
            'welcome_body' => 'Tetapkan kata sandi Anda untuk memverifikasi email ini dan mulai menggunakan akun PekanClip.',
            'reset_body' => 'Kami menerima permintaan untuk mengatur ulang kata sandi akun PekanClip Anda.',
            'button' => 'Tetapkan kata sandi',
            'expiry' => 'Tautan ini berlaku 24 jam dan hanya dapat digunakan sekali.',
            'ignore' => 'Jika Anda tidak meminta ini, abaikan email ini.',
        ],
        'en' => [
            'welcome_subject' => 'Verify your email for PekanClip',
            'reset_subject' => 'Reset your PekanClip password',
            'welcome_heading' => 'Welcome to PekanClip',
            'reset_heading' => 'Reset your password',
            'greeting' => 'Hi',
            'welcome_body' => 'Set your password to verify this email and start using your PekanClip account.',
            'reset_body' => 'We received a request to reset the password of your PekanClip account.',
            'button' => 'Set password',
            'expiry' => 'This link works for 24 hours and only once.',
            'ignore' => "If you didn't ask for this, ignore this email.",
        ],
    ];

    /** Decisions 30, 42: the clip review outcome; `:campaign` and `:reason` are filled in. */
    private const REVIEW = [
        'ms' => [
            'approved_subject' => 'Klip anda telah diluluskan',
            'approved_body' => 'Klip anda untuk kempen ":campaign" telah disemak dan diluluskan. Ia terus dikira untuk tempoh 30 harinya.',
            'rejected_subject' => 'Klip anda tidak diluluskan',
            'rejected_body' => 'Klip anda untuk kempen ":campaign" tidak diluluskan. Sebab: :reason. Apa-apa pendapatan daripada klip ini tidak dibayar, dan video ini tidak boleh dihantar semula.',
            'greeting' => 'Hai',
            'button' => 'Lihat klip saya',
        ],
        'id' => [
            'approved_subject' => 'Klip Anda disetujui',
            'approved_body' => 'Klip Anda untuk kampanye ":campaign" sudah direview dan disetujui. Klip tetap dihitung selama 30 harinya.',
            'rejected_subject' => 'Klip Anda tidak disetujui',
            'rejected_body' => 'Klip Anda untuk kampanye ":campaign" tidak disetujui. Alasan: :reason. Penghasilan dari klip ini tidak dibayar, dan video ini tidak dapat dikirim ulang.',
            'greeting' => 'Hai',
            'button' => 'Lihat klip saya',
        ],
        'en' => [
            'approved_subject' => 'Your clip was approved',
            'approved_body' => 'Your clip for the ":campaign" campaign was reviewed and approved. It keeps counting for its 30 days.',
            'rejected_subject' => 'Your clip was not approved',
            'rejected_body' => 'Your clip for the ":campaign" campaign was not approved. Reason: :reason. Anything it earned is not paid, and this video cannot be submitted again.',
            'greeting' => 'Hi',
            'button' => 'See my clips',
        ],
    ];

    /** @return array{subject: string, greeting: string, body: string, button: string} */
    public static function review(string $language, bool $approved, string $campaign, ?string $reason): array
    {
        $s = self::REVIEW[$language] ?? self::REVIEW['en'];
        $key = $approved ? 'approved' : 'rejected';

        return [
            'subject' => $s["{$key}_subject"],
            'greeting' => $s['greeting'],
            'body' => strtr($s["{$key}_body"], [':campaign' => $campaign, ':reason' => (string) $reason]),
            'button' => $s['button'],
        ];
    }

    public static function subject(string $language, bool $welcome): string
    {
        return self::strings($language)[$welcome ? 'welcome_subject' : 'reset_subject'];
    }

    /** @return array{heading: string, greeting: string, body: string, button: string, expiry: string, ignore: string} */
    public static function setPassword(string $language, bool $welcome): array
    {
        $s = self::strings($language);

        return [
            'heading' => $s[$welcome ? 'welcome_heading' : 'reset_heading'],
            'greeting' => $s['greeting'],
            'body' => $s[$welcome ? 'welcome_body' : 'reset_body'],
            'button' => $s['button'],
            'expiry' => $s['expiry'],
            'ignore' => $s['ignore'],
        ];
    }

    /** @return array<string, string> */
    private static function strings(string $language): array
    {
        return self::SET_PASSWORD[$language] ?? self::SET_PASSWORD['en'];
    }
}
