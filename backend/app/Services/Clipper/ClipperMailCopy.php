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

    /** Y26: the reviewer did not see the disclosure label; `:campaign` is filled in. */
    private const ASK_LABEL = [
        'ms' => [
            'subject' => 'Sila hidupkan label pada klip anda',
            'tiktok' => 'Kami tidak nampak label pendedahan pada klip anda untuk kempen ":campaign". Di TikTok, buka video itu, tekan "...", pilih Ad settings dan hidupkan "Disclose commercial content". TikTok kata tetapan ini tidak mengubah cara video anda diedarkan.',
            'youtube' => 'Kami tidak nampak label promosi berbayar pada klip anda untuk kempen ":campaign". Di YouTube Studio, buka video itu, pilih "More options" dan tandakan kotak promosi berbayar.',
            'after' => ' Klip anda kekal dalam semakan, dan pendapatannya dibayar selepas kami meluluskannya. Anda tidak perlu menghantarnya semula.',
        ],
        'id' => [
            'subject' => 'Mohon aktifkan label pada klip Anda',
            'tiktok' => 'Kami tidak melihat label pengungkapan pada klip Anda untuk kampanye ":campaign". Di TikTok, buka video itu, ketuk "...", pilih Ad settings, lalu aktifkan "Disclose commercial content". TikTok menyatakan pengaturan ini tidak mengubah cara video Anda didistribusikan.',
            'youtube' => 'Kami tidak melihat label promosi berbayar pada klip Anda untuk kampanye ":campaign". Di YouTube Studio, buka video itu, pilih "More options", lalu centang kotak promosi berbayar.',
            'after' => ' Klip Anda tetap dalam review, dan penghasilannya dibayar setelah kami menyetujuinya. Anda tidak perlu mengirimnya lagi.',
        ],
        'en' => [
            'subject' => 'Please turn on the label on your clip',
            'tiktok' => 'We could not see the disclosure label on your clip for the ":campaign" campaign. On TikTok, open the video, tap "...", choose Ad settings and turn on "Disclose commercial content". TikTok says this setting does not change how your video is distributed.',
            'youtube' => 'We could not see the paid promotion label on your clip for the ":campaign" campaign. In YouTube Studio, open the video, choose "More options" and tick the paid promotion box.',
            'after' => ' Your clip stays in review, and what it earns is paid once we approve it. You do not need to submit it again.',
        ],
    ];

    /**
     * ADR-148 PR 6 (W3, decision 42): bank details changed, a payout ticket opened, a payout sent.
     * `:gross`, `:fee`, `:sent` and `:account` are filled in.
     */
    private const MONEY = [
        'ms' => [
            'greeting' => 'Hai',
            'bank_changed_subject' => 'Butiran bank PekanClip anda telah ditukar',
            'bank_changed_body' => 'Butiran bank untuk bayaran PekanClip anda telah ditukar kepada akaun :account. Bayaran seterusnya dihantar ke akaun ini. Jika bukan anda yang membuat perubahan ini, tukar kata laluan anda dan hubungi kami segera.',
            'opened_subject' => 'Bayaran PekanClip anda sedang diproses',
            'opened_body' => 'Bayaran bulanan anda sebanyak :gross sedang diproses dan akan dipindahkan dalam 7 hari pertama bulan ini.',
            'opened_fee_body' => 'Bayaran bulanan anda sebanyak :gross sedang diproses. Caj pemindahan antarabangsa (:fee) ditolak, jadi kami menghantar :sent dalam 7 hari pertama bulan ini.',
            'sent_subject' => 'Bayaran PekanClip anda telah dihantar',
            'sent_body' => 'Kami telah memindahkan :sent ke akaun bank anda.',
            'button' => 'Lihat bayaran saya',
        ],
        'id' => [
            'greeting' => 'Hai',
            'bank_changed_subject' => 'Detail bank PekanClip Anda telah diubah',
            'bank_changed_body' => 'Detail bank untuk pembayaran PekanClip Anda telah diubah ke rekening :account. Pembayaran berikutnya dikirim ke rekening ini. Jika bukan Anda yang mengubahnya, ganti kata sandi Anda dan segera hubungi kami.',
            'opened_subject' => 'Pembayaran PekanClip Anda sedang diproses',
            'opened_body' => 'Pembayaran bulanan Anda sebesar :gross sedang diproses dan akan ditransfer dalam 7 hari pertama bulan ini.',
            'opened_fee_body' => 'Pembayaran bulanan Anda sebesar :gross sedang diproses. Biaya transfer internasional (:fee) dipotong, jadi kami mengirim :sent dalam 7 hari pertama bulan ini.',
            'sent_subject' => 'Pembayaran PekanClip Anda telah dikirim',
            'sent_body' => 'Kami telah mentransfer :sent ke rekening bank Anda.',
            'button' => 'Lihat pembayaran saya',
        ],
        'en' => [
            'greeting' => 'Hi',
            'bank_changed_subject' => 'Your PekanClip bank details were changed',
            'bank_changed_body' => 'The bank details for your PekanClip payouts were changed to account :account. Your next payout goes to this account. If you did not make this change, change your password and contact us at once.',
            'opened_subject' => 'Your PekanClip payout is being processed',
            'opened_body' => 'Your monthly payout of :gross is being processed and will be transferred within the first 7 days of this month.',
            'opened_fee_body' => 'Your monthly payout of :gross is being processed. The international transfer fee (:fee) is deducted, so we send :sent within the first 7 days of this month.',
            'sent_subject' => 'Your PekanClip payout was sent',
            'sent_body' => 'We transferred :sent to your bank account.',
            'button' => 'See my payouts',
        ],
    ];

    /**
     * @param  'bank_changed'|'opened'|'sent'  $kind
     * @return array{subject: string, greeting: string, body: string, button: string}
     */
    public static function money(string $language, string $kind, int $grossSen = 0, int $feeSen = 0, string $account = ''): array
    {
        $s = self::MONEY[$language] ?? self::MONEY['en'];
        $rm = fn (int $sen) => 'RM'.number_format($sen / 100, 2);
        $body = $kind === 'opened' && $feeSen > 0 ? 'opened_fee_body' : "{$kind}_body";

        return [
            'subject' => $s["{$kind}_subject"],
            'greeting' => $s['greeting'],
            'body' => strtr($s[$body], [':gross' => $rm($grossSen), ':fee' => $rm($feeSen), ':sent' => $rm($grossSen - $feeSen), ':account' => $account]),
            'button' => $s['button'],
        ];
    }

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

    /** @return array{subject: string, greeting: string, body: string, button: string} */
    public static function askLabel(string $language, string $platform, string $campaign): array
    {
        $language = isset(self::ASK_LABEL[$language]) ? $language : 'en';
        $s = self::ASK_LABEL[$language];

        return [
            'subject' => $s['subject'],
            'greeting' => self::REVIEW[$language]['greeting'],
            'body' => strtr($s[$platform], [':campaign' => $campaign]).$s['after'],
            'button' => self::REVIEW[$language]['button'],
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
