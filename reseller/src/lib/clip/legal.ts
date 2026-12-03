import type { Locale } from "@/lib/clip/i18n";

/**
 * ADR-148 decision 21 and the 2026-12-01 addendum: PekanClip's Terms and Privacy Policy in Malay,
 * Indonesian and English. Drafted by Claude from ADR-148, reviewed by the founder. They include
 * the clauses YouTube's Developer Policies §III.A require (users bound by the YouTube Terms; the
 * Privacy Policy names YouTube API Services and links the Google Privacy Policy) and TikTok's
 * answers of 2026-11-25 (our count is final; TikTok data deleted on disconnect) and its written
 * consent of 2026-12-02 (consent addendum C3, C4, C7–C9: Malaysia and Indonesia only; 30 days from
 * submission; the caption is checked, not kept; a paid clip's counted views stay in its payout
 * record; no paid promotion). Bump
 * `ClipperTerms::VERSION` in the backend when the Terms change.
 */

export interface LegalDoc {
  title: string;
  updated: string;
  sections: { heading: string; body: string[] }[];
}

const UPDATED = "2026-12-03";

const TERMS: Record<Locale, LegalDoc> = {
  en: {
    title: "PekanClip Terms",
    updated: `Last updated ${UPDATED}`,
    sections: [
      { heading: "1. Who we are", body: ["PekanClip is a program run by PekanGame, a game top-up store operated by LWF Group Sdn. Bhd. (202601038896), Malaysia (\"we\"). These Terms are an agreement between you and us. By creating an account you accept them."] },
      { heading: "2. Who can join", body: ["You must be 18 or older and live in Malaysia or Indonesia. One person may hold one account. You may connect up to three accounts per platform, and each platform account can belong to only one PekanClip account, ever.", "You must give true details. We may ask you to prove your age or identity before a payout."] },
      { heading: "3. Campaigns", body: ["Each campaign names a PekanGame creator (KOL), a brief, source videos, a required hashtag, the platforms allowed, a rate per 1,000 views and a total budget. The creator has agreed in writing that clips may be made from their content. You may use only the source material the campaign provides, and you must not change its meaning.", "A campaign may close at any time. When its budget is used, no more clips or views earn."] },
      { heading: "4. Clip rules", body: ["Every clip must be your own edit, posted publicly on one of your connected accounts after the campaign opened, with the campaign hashtag in the caption.", "On TikTok, turn on \"Disclose commercial content\"; on YouTube, tick the paid promotion box. You confirm this when you submit, and we check it during review.", "Do not buy views or promote a clip with paid ads (including TikTok Promote), use bots, spam, mislead viewers, re-upload the same edit across accounts, or delete, hide or edit the clip in a way that breaks these rules during its 30 days."] },
      { heading: "5. Connected platforms", body: ["We read your clips through the official TikTok and YouTube APIs only. Using PekanClip with YouTube content means you also agree to be bound by the YouTube Terms of Service (https://www.youtube.com/t/terms). TikTok's own terms also apply to your TikTok account."] },
      { heading: "6. How views are counted", body: ["We read each clip's views from the platform at our checks, about every 12 hours, for 30 days from when you submit the clip. The views counted are the highest figure we have read. This figure is not real-time and may differ from what the app shows; our count is final, and a difference is not a claim.", "You earn the campaign rate for each 1,000 counted views, until the campaign budget is used."] },
      { heading: "7. Review and reversal", body: ["We review some clips (for example your first clips, larger earners, flagged and sampled clips). A clip under review keeps earning, but its earnings are not paid until it is approved.", "If a clip breaks these Terms, or is deleted, made private or loses its hashtag within its 30 days, we may reject it and reverse what it earned. A reversal after a payout is taken from your future earnings."] },
      { heading: "8. Payouts", body: ["Earnings are paid monthly by bank transfer in Malaysian ringgit, once your approved balance is at least RM50 (Malaysian bank) or RM100 (bank outside Malaysia). A balance below the minimum waits for the next month.", "For a bank outside Malaysia, the transfer fee and any intermediary or receiving bank fees are deducted from your payout. You are responsible for correct bank details and for your own taxes."] },
      { heading: "9. Suspension and closing", body: ["We may suspend or close an account that breaks these Terms, and withhold earnings that came from a breach. You may close your account at any time; approved earnings above the minimum are paid in the next payout."] },
      { heading: "10. Changes and law", body: ["We may change these Terms; we tell you by email and ask you to accept the new version before you continue. These Terms are governed by the laws of Malaysia.", "Contact: business@pekangame.com."] },
    ],
  },
  ms: {
    title: "Terma PekanClip",
    updated: `Dikemas kini ${UPDATED}`,
    sections: [
      { heading: "1. Siapa kami", body: ["PekanClip ialah program yang dijalankan oleh PekanGame, kedai top-up game yang dikendalikan oleh LWF Group Sdn. Bhd. (202601038896), Malaysia (\"kami\"). Terma ini ialah perjanjian antara anda dengan kami. Dengan mencipta akaun, anda menerimanya."] },
      { heading: "2. Siapa boleh menyertai", body: ["Anda mesti berumur 18 tahun ke atas dan tinggal di Malaysia atau Indonesia. Seorang hanya boleh ada satu akaun. Anda boleh menyambung sehingga tiga akaun bagi setiap platform, dan setiap akaun platform hanya boleh menjadi milik satu akaun PekanClip, selama-lamanya.", "Anda mesti memberi butiran yang benar. Kami boleh meminta bukti umur atau identiti sebelum pembayaran."] },
      { heading: "3. Kempen", body: ["Setiap kempen menamakan seorang kreator (KOL) PekanGame, brief, video sumber, hashtag wajib, platform yang dibenarkan, kadar bagi setiap 1,000 view dan jumlah bajet. Kreator itu telah bersetuju secara bertulis bahawa klip boleh dibuat daripada kandungannya. Anda hanya boleh menggunakan bahan sumber yang diberi oleh kempen, dan tidak boleh mengubah maksudnya.", "Kempen boleh ditutup pada bila-bila masa. Apabila bajetnya habis, klip dan view tidak lagi mendapat bayaran."] },
      { heading: "4. Peraturan klip", body: ["Setiap klip mesti suntingan anda sendiri, disiarkan secara awam di salah satu akaun yang disambung selepas kempen dibuka, dengan hashtag kempen dalam kapsyen.", "Di TikTok, hidupkan \"Disclose commercial content\"; di YouTube, tandakan kotak promosi berbayar. Anda mengesahkannya semasa menghantar, dan kami menyemaknya semasa semakan.", "Jangan beli view atau promosikan klip dengan iklan berbayar (termasuk TikTok Promote), guna bot, spam, mengelirukan penonton, memuat naik suntingan yang sama di beberapa akaun, atau memadam, menyembunyikan atau mengubah klip sehingga melanggar peraturan ini dalam tempoh 30 harinya."] },
      { heading: "5. Platform yang disambung", body: ["Kami membaca klip anda melalui API rasmi TikTok dan YouTube sahaja. Menggunakan PekanClip dengan kandungan YouTube bermaksud anda juga bersetuju untuk terikat dengan Terma Perkhidmatan YouTube (https://www.youtube.com/t/terms). Terma TikTok sendiri juga terpakai pada akaun TikTok anda."] },
      { heading: "6. Cara view dikira", body: ["Kami membaca view setiap klip daripada platform semasa semakan kami, kira-kira setiap 12 jam, selama 30 hari dari saat anda menghantar klip. View yang dikira ialah angka tertinggi yang kami baca. Angka ini bukan masa nyata dan mungkin berbeza daripada yang ditunjukkan oleh aplikasi; kiraan kami adalah muktamad, dan perbezaan bukan satu tuntutan.", "Anda mendapat kadar kempen bagi setiap 1,000 view yang dikira, sehingga bajet kempen habis."] },
      { heading: "7. Semakan dan pembalikan", body: ["Kami menyemak sebahagian klip (contohnya klip pertama anda, klip yang mendapat lebih, dan klip yang ditanda atau dipilih secara rawak). Klip dalam semakan terus mendapat bayaran, tetapi tidak dibayar sehingga diluluskan.", "Jika klip melanggar Terma ini, atau dipadam, dijadikan peribadi atau hilang hashtag dalam tempoh 30 harinya, kami boleh menolaknya dan membalikkan apa yang diperolehnya. Pembalikan selepas pembayaran ditolak daripada pendapatan anda yang akan datang."] },
      { heading: "8. Pembayaran", body: ["Pendapatan dibayar setiap bulan melalui pindahan bank dalam ringgit Malaysia, apabila baki yang diluluskan sekurang-kurangnya RM50 (bank Malaysia) atau RM100 (bank di luar Malaysia). Baki di bawah minimum menunggu bulan berikutnya.", "Bagi bank di luar Malaysia, caj pindahan dan sebarang caj bank perantara atau penerima ditolak daripada bayaran anda. Anda bertanggungjawab atas butiran bank yang betul dan cukai anda sendiri."] },
      { heading: "9. Penggantungan dan penutupan", body: ["Kami boleh menggantung atau menutup akaun yang melanggar Terma ini, dan menahan pendapatan yang datang daripada pelanggaran. Anda boleh menutup akaun pada bila-bila masa; pendapatan yang diluluskan melebihi minimum dibayar pada pembayaran berikutnya."] },
      { heading: "10. Perubahan dan undang-undang", body: ["Kami boleh mengubah Terma ini; kami memaklumkan melalui email dan meminta anda menerima versi baharu sebelum meneruskan. Terma ini ditadbir oleh undang-undang Malaysia.", "Hubungi: business@pekangame.com."] },
    ],
  },
  id: {
    title: "Ketentuan PekanClip",
    updated: `Diperbarui ${UPDATED}`,
    sections: [
      { heading: "1. Siapa kami", body: ["PekanClip adalah program yang dijalankan oleh PekanGame, toko top-up game yang dioperasikan oleh LWF Group Sdn. Bhd. (202601038896), Malaysia (\"kami\"). Ketentuan ini adalah perjanjian antara Anda dan kami. Dengan membuat akun, Anda menerimanya."] },
      { heading: "2. Siapa yang bisa bergabung", body: ["Anda harus berusia 18 tahun ke atas dan tinggal di Malaysia atau Indonesia. Satu orang hanya boleh punya satu akun. Anda dapat menghubungkan hingga tiga akun per platform, dan setiap akun platform hanya dapat dimiliki satu akun PekanClip, selamanya.", "Anda harus memberikan data yang benar. Kami dapat meminta bukti usia atau identitas sebelum pembayaran."] },
      { heading: "3. Kampanye", body: ["Setiap kampanye menyebutkan seorang kreator (KOL) PekanGame, brief, video sumber, hashtag wajib, platform yang diizinkan, tarif per 1.000 views, dan total anggaran. Kreator tersebut telah setuju secara tertulis bahwa kontennya boleh dibuat klip. Anda hanya boleh memakai materi sumber dari kampanye, dan tidak boleh mengubah maknanya.", "Kampanye dapat ditutup kapan saja. Setelah anggarannya habis, klip dan views tidak lagi menghasilkan bayaran."] },
      { heading: "4. Aturan klip", body: ["Setiap klip harus hasil edit Anda sendiri, diunggah secara publik di salah satu akun yang terhubung setelah kampanye dibuka, dengan hashtag kampanye di caption.", "Di TikTok, aktifkan \"Disclose commercial content\"; di YouTube, centang kotak promosi berbayar. Anda menyatakannya saat mengirim, dan kami memeriksanya saat review.", "Jangan membeli views atau mempromosikan klip dengan iklan berbayar (termasuk TikTok Promote), memakai bot, spam, menyesatkan penonton, mengunggah ulang edit yang sama di beberapa akun, atau menghapus, menyembunyikan, atau mengubah klip sehingga melanggar aturan ini selama 30 harinya."] },
      { heading: "5. Platform yang terhubung", body: ["Kami membaca klip Anda hanya melalui API resmi TikTok dan YouTube. Memakai PekanClip dengan konten YouTube berarti Anda juga setuju untuk terikat pada Persyaratan Layanan YouTube (https://www.youtube.com/t/terms). Ketentuan TikTok sendiri juga berlaku untuk akun TikTok Anda."] },
      { heading: "6. Cara views dihitung", body: ["Kami membaca views setiap klip dari platform saat pemeriksaan kami, sekitar setiap 12 jam, selama 30 hari sejak Anda mengirim klip. Views yang dihitung adalah angka tertinggi yang kami baca. Angka ini tidak real-time dan bisa berbeda dari yang ditampilkan aplikasi; hitungan kami bersifat final, dan perbedaan bukan dasar klaim.", "Anda mendapat tarif kampanye untuk setiap 1.000 views yang dihitung, sampai anggaran kampanye habis."] },
      { heading: "7. Review dan pembatalan", body: ["Kami mereview sebagian klip (misalnya klip pertama Anda, klip dengan pendapatan besar, serta klip yang ditandai atau diambil sampel). Klip yang sedang direview tetap menghasilkan, tetapi baru dibayar setelah disetujui.", "Jika klip melanggar Ketentuan ini, atau dihapus, dijadikan privat, atau kehilangan hashtag dalam 30 harinya, kami dapat menolaknya dan membatalkan pendapatannya. Pembatalan setelah pembayaran dipotong dari pendapatan Anda berikutnya."] },
      { heading: "8. Pembayaran", body: ["Pendapatan dibayar bulanan lewat transfer bank dalam ringgit Malaysia, setelah saldo yang disetujui minimal RM50 (bank Malaysia) atau RM100 (bank di luar Malaysia). Saldo di bawah minimum menunggu bulan berikutnya.", "Untuk bank di luar Malaysia, biaya transfer dan biaya bank perantara atau penerima dipotong dari pembayaran Anda. Anda bertanggung jawab atas data bank yang benar dan pajak Anda sendiri."] },
      { heading: "9. Penangguhan dan penutupan", body: ["Kami dapat menangguhkan atau menutup akun yang melanggar Ketentuan ini, dan menahan pendapatan yang berasal dari pelanggaran. Anda dapat menutup akun kapan saja; pendapatan yang disetujui di atas minimum dibayar pada pembayaran berikutnya."] },
      { heading: "10. Perubahan dan hukum", body: ["Kami dapat mengubah Ketentuan ini; kami memberi tahu lewat email dan meminta Anda menerima versi baru sebelum melanjutkan. Ketentuan ini tunduk pada hukum Malaysia.", "Kontak: business@pekangame.com."] },
    ],
  },
};

const PRIVACY: Record<Locale, LegalDoc> = {
  en: {
    title: "PekanClip Privacy Policy",
    updated: `Last updated ${UPDATED}`,
    sections: [
      { heading: "1. Who is responsible", body: ["LWF Group Sdn. Bhd. (202601038896), Malaysia, operator of PekanGame and PekanClip, is responsible for your personal data. Contact: business@pekangame.com."] },
      { heading: "2. What we collect", body: ["Account: display name, email, phone, country, language, date of birth, the Terms version you accepted, and the time and IP address of your sign-up. If you sign in with Google, we receive only your Google account's name and email address and whether Google has verified it.", "Platforms: for each connected account, a one-way code made from its TikTok or YouTube ID (so one account can belong to only one clipper), and for each clip, its link, whether its caption had the campaign hashtag, and the view counts we read.", "Payouts: bank name, account number, account holder and, for banks outside Malaysia, the SWIFT code and bank country. Review notes about your clips."] },
      { heading: "3. YouTube API Services", body: ["PekanClip uses YouTube API Services to read the public view count and channel of the YouTube videos you submit. Google's Privacy Policy applies to that data: https://policies.google.com/privacy. If you connect a Google account, you can remove our access at https://security.google.com/settings/security/permissions."] },
      { heading: "4. TikTok", body: ["If you connect TikTok, we receive your basic profile (display name and profile picture) and, through TikTok's official API, read only the view count and caption of the clips you submit. We read the caption to check the hashtag and do not keep it. When you disconnect TikTok or close your account, we delete your TikTok tokens and TikTok data at once, keeping only the payout record of each paid clip (amount, rate, clip link and its counted views). A clip not yet paid keeps its earnings, without its view figure."] },
      { heading: "5. How we use it", body: ["To run your account, check that clips are yours and follow the rules, count views, pay you, prevent fraud, keep payment and tax records, and email you about your account. We do not sell your data and do not use it for advertising."] },
      { heading: "6. Who we share it with", body: ["Service providers that run PekanClip for us (hosting, our email service, Cloudflare's bot check) and our bank for payouts; authorities when the law requires it. Each receives only what it needs."] },
      { heading: "7. Where it is processed", body: ["Your data is processed in Malaysia and by our service providers, which may be in other countries. If you live outside Malaysia (for example Indonesia), you agree at sign-up to this processing outside your country."] },
      { heading: "8. How long we keep it", body: ["View counts read from the platforms are deleted after 30 days. Payout and fraud records are kept as long as accounting and tax law requires. Platform tokens and raw data are deleted when you disconnect or close your account."] },
      { heading: "9. Your rights", body: ["You may ask to see, correct or delete your data, or withdraw your consent, by emailing business@pekangame.com. Withdrawing consent closes your account; records the law requires us to keep stay."] },
      { heading: "10. Changes", body: ["We tell you by email before a change that affects you takes effect."] },
    ],
  },
  ms: {
    title: "Dasar Privasi PekanClip",
    updated: `Dikemas kini ${UPDATED}`,
    sections: [
      { heading: "1. Siapa yang bertanggungjawab", body: ["LWF Group Sdn. Bhd. (202601038896), Malaysia, pengendali PekanGame dan PekanClip, bertanggungjawab atas data peribadi anda. Hubungi: business@pekangame.com."] },
      { heading: "2. Apa yang kami kumpul", body: ["Akaun: nama paparan, email, telefon, negara, bahasa, tarikh lahir, versi Terma yang anda terima, serta masa dan alamat IP semasa anda mendaftar. Jika anda log masuk dengan Google, kami hanya menerima nama dan alamat email akaun Google anda serta sama ada Google telah mengesahkannya.", "Platform: bagi setiap akaun yang disambung, satu kod sehala yang dibuat daripada ID TikTok atau YouTube (supaya satu akaun hanya milik seorang clipper), dan bagi setiap klip, pautan, sama ada kapsyennya ada hashtag kempen, dan bilangan view yang kami baca.", "Pembayaran: nama bank, nombor akaun, pemegang akaun dan, bagi bank di luar Malaysia, kod SWIFT dan negara bank. Nota semakan tentang klip anda."] },
      { heading: "3. YouTube API Services", body: ["PekanClip menggunakan YouTube API Services untuk membaca bilangan view awam dan channel video YouTube yang anda hantar. Dasar Privasi Google terpakai pada data itu: https://policies.google.com/privacy. Jika anda menyambung akaun Google, anda boleh membuang akses kami di https://security.google.com/settings/security/permissions."] },
      { heading: "4. TikTok", body: ["Jika anda menyambung TikTok, kami menerima profil asas anda (nama paparan dan gambar profil) dan, melalui API rasmi TikTok, hanya membaca bilangan view dan kapsyen klip yang anda hantar. Kapsyen dibaca untuk menyemak hashtag dan tidak disimpan. Apabila anda memutuskan sambungan TikTok atau menutup akaun, kami memadam token dan data TikTok anda serta-merta, dan hanya menyimpan rekod pembayaran bagi setiap klip yang telah dibayar (jumlah, kadar, pautan klip dan view yang dikira). Klip yang belum dibayar mengekalkan pendapatannya, tanpa angka view."] },
      { heading: "5. Cara kami menggunakannya", body: ["Untuk menjalankan akaun anda, menyemak bahawa klip milik anda dan mengikut peraturan, mengira view, membayar anda, mencegah penipuan, menyimpan rekod pembayaran dan cukai, dan menghantar email tentang akaun anda. Kami tidak menjual data anda dan tidak menggunakannya untuk pengiklanan."] },
      { heading: "6. Dengan siapa kami berkongsi", body: ["Penyedia perkhidmatan yang menjalankan PekanClip untuk kami (hosting, perkhidmatan email kami, semakan bot Cloudflare) dan bank kami untuk pembayaran; pihak berkuasa apabila undang-undang memerlukannya. Setiap pihak hanya menerima apa yang diperlukan."] },
      { heading: "7. Di mana ia diproses", body: ["Data anda diproses di Malaysia dan oleh penyedia perkhidmatan kami, yang mungkin berada di negara lain. Jika anda tinggal di luar Malaysia (contohnya Indonesia), anda bersetuju semasa mendaftar dengan pemprosesan di luar negara anda ini."] },
      { heading: "8. Berapa lama kami simpan", body: ["Bilangan view yang dibaca daripada platform dipadam selepas 30 hari. Rekod pembayaran dan penipuan disimpan selama yang diperlukan oleh undang-undang perakaunan dan cukai. Token platform dan data mentah dipadam apabila anda memutuskan sambungan atau menutup akaun."] },
      { heading: "9. Hak anda", body: ["Anda boleh meminta untuk melihat, membetulkan atau memadam data anda, atau menarik balik persetujuan, dengan email ke business@pekangame.com. Menarik balik persetujuan akan menutup akaun anda; rekod yang wajib disimpan oleh undang-undang kekal."] },
      { heading: "10. Perubahan", body: ["Kami memaklumkan melalui email sebelum perubahan yang menjejaskan anda berkuat kuasa."] },
    ],
  },
  id: {
    title: "Kebijakan Privasi PekanClip",
    updated: `Diperbarui ${UPDATED}`,
    sections: [
      { heading: "1. Siapa yang bertanggung jawab", body: ["LWF Group Sdn. Bhd. (202601038896), Malaysia, operator PekanGame dan PekanClip, bertanggung jawab atas data pribadi Anda. Kontak: business@pekangame.com."] },
      { heading: "2. Apa yang kami kumpulkan", body: ["Akun: nama tampilan, email, telepon, negara, bahasa, tanggal lahir, versi Ketentuan yang Anda terima, serta waktu dan alamat IP saat Anda mendaftar. Jika Anda masuk dengan Google, kami hanya menerima nama dan alamat email akun Google Anda serta apakah Google sudah memverifikasinya.", "Platform: untuk setiap akun yang terhubung, kode satu arah yang dibuat dari ID TikTok atau YouTube (agar satu akun hanya dimiliki satu clipper), dan untuk setiap klip, tautan, apakah caption-nya memuat hashtag kampanye, dan jumlah views yang kami baca.", "Pembayaran: nama bank, nomor rekening, pemilik rekening, dan untuk bank di luar Malaysia, kode SWIFT dan negara bank. Catatan review tentang klip Anda."] },
      { heading: "3. YouTube API Services", body: ["PekanClip memakai YouTube API Services untuk membaca jumlah views publik dan channel dari video YouTube yang Anda kirim. Kebijakan Privasi Google berlaku untuk data tersebut: https://policies.google.com/privacy. Jika Anda menghubungkan akun Google, Anda dapat mencabut akses kami di https://security.google.com/settings/security/permissions."] },
      { heading: "4. TikTok", body: ["Jika Anda menghubungkan TikTok, kami menerima profil dasar Anda (nama tampilan dan foto profil) dan, melalui API resmi TikTok, hanya membaca jumlah views dan caption klip yang Anda kirim. Caption dibaca untuk memeriksa hashtag dan tidak disimpan. Saat Anda memutus TikTok atau menutup akun, kami langsung menghapus token dan data TikTok Anda, dan hanya menyimpan catatan pembayaran untuk setiap klip yang sudah dibayar (jumlah, tarif, tautan klip, dan views yang dihitung). Klip yang belum dibayar tetap mempertahankan penghasilannya, tanpa angka views."] },
      { heading: "5. Cara kami menggunakannya", body: ["Untuk menjalankan akun Anda, memastikan klip milik Anda dan sesuai aturan, menghitung views, membayar Anda, mencegah kecurangan, menyimpan catatan pembayaran dan pajak, serta mengirim email tentang akun Anda. Kami tidak menjual data Anda dan tidak memakainya untuk iklan."] },
      { heading: "6. Dengan siapa kami membagikannya", body: ["Penyedia layanan yang menjalankan PekanClip untuk kami (hosting, layanan email kami, pemeriksaan bot Cloudflare) dan bank kami untuk pembayaran; otoritas jika diwajibkan hukum. Masing-masing hanya menerima yang diperlukan."] },
      { heading: "7. Di mana data diproses", body: ["Data Anda diproses di Malaysia dan oleh penyedia layanan kami, yang mungkin berada di negara lain. Jika Anda tinggal di luar Malaysia (misalnya Indonesia), saat mendaftar Anda menyetujui pemrosesan di luar negara Anda ini."] },
      { heading: "8. Berapa lama kami menyimpannya", body: ["Jumlah views yang dibaca dari platform dihapus setelah 30 hari. Catatan pembayaran dan kecurangan disimpan selama diwajibkan hukum akuntansi dan pajak. Token platform dan data mentah dihapus saat Anda memutus koneksi atau menutup akun."] },
      { heading: "9. Hak Anda", body: ["Anda dapat meminta untuk melihat, memperbaiki, atau menghapus data Anda, atau menarik persetujuan, dengan email ke business@pekangame.com. Menarik persetujuan akan menutup akun Anda; catatan yang wajib disimpan menurut hukum tetap disimpan."] },
      { heading: "10. Perubahan", body: ["Kami memberi tahu lewat email sebelum perubahan yang memengaruhi Anda berlaku."] },
    ],
  },
};

export function termsDoc(locale: Locale): LegalDoc {
  return TERMS[locale];
}

export function privacyDoc(locale: Locale): LegalDoc {
  return PRIVACY[locale];
}
