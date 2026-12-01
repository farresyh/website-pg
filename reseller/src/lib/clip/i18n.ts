/**
 * ADR-148 S8: PekanClip's three languages as plain typed dictionaries. No i18n library exists in
 * any app and none is added. English is the shape every other language must match (the test checks
 * the keys). The locale comes from the clipper's profile after sign-in, or the `pekanclip_lang`
 * cookie before it.
 */

export const LOCALES = ["ms", "id", "en"] as const;
export type Locale = (typeof LOCALES)[number];
export const DEFAULT_LOCALE: Locale = "ms";
export const LOCALE_COOKIE = "pekanclip_lang";
export const LOCALE_LABELS: Record<Locale, string> = { ms: "Bahasa Melayu", id: "Bahasa Indonesia", en: "English" };

export function isLocale(value: unknown): value is Locale {
  return typeof value === "string" && (LOCALES as readonly string[]).includes(value);
}

const en = {
  nav: { home: "Home", login: "Sign in", signup: "Sign up", terms: "Terms", privacy: "Privacy", logout: "Sign out", language: "Language" },
  footer: {
    operator: "PekanClip is run by PekanGame, operated by LWF Group Sdn. Bhd. (202601038896), Malaysia.",
    youtubeTerms: "YouTube Terms of Service",
    googlePrivacy: "Google Privacy Policy",
  },
  landing: {
    title: "Clip our creators. Get paid for the views.",
    lead: "PekanClip pays you for short clips of PekanGame's creator campaigns that you post on your own TikTok or YouTube Shorts account. You earn a fixed rate for every 1,000 views your clip gets.",
    how: "How it works",
    steps: [
      ["Join a campaign", "Each campaign has a brief, the creator's source videos, a required hashtag and a rate per 1,000 views."],
      ["Post your clip", "Edit your own clip, post it publicly on your connected account with the campaign hashtag and the platform's paid-promotion label, then submit the link."],
      ["Earn per view", "We read your clip's views from the platform's official API for 30 days and credit you as they grow, until the campaign budget is used."],
      ["Get paid monthly", "Your balance is paid by bank transfer each month once it reaches the minimum."],
    ],
    rules: "Every clip must be your own edit, must keep the hashtag and the paid-promotion label on, and must stay public. Bought or fake views end your account.",
    closedTitle: "Sign-ups open soon",
    closedText: "PekanClip is not taking sign-ups yet. Campaigns open once our connections to TikTok and YouTube are approved.",
    openCta: "Create an account",
    loginCta: "I already have an account",
  },
  signup: {
    title: "Create your PekanClip account",
    lead: "No password yet: we email you a link to set one, which also confirms your email.",
    displayName: "Display name",
    email: "Email",
    phone: "Phone (WhatsApp), with country code",
    country: "Country you live in",
    language: "Language for emails",
    dob: "Date of birth",
    dobHint: "PekanClip is for people aged 18 and over.",
    acceptTerms: "I have read and accept the PekanClip Terms.",
    consent: "I agree that PekanGame processes my details in Malaysia, as the Privacy Policy describes, including when I live in another country.",
    submit: "Create account",
    sending: "Sending…",
    sentTitle: "Check your email",
    sentText: "If this email can be used, we sent it a link to set your password. Open it within 24 hours. No email? Check your spam folder.",
    closed: "Sign-ups are not open right now.",
    checking: "Checking your browser…",
    verifyUnavailable: "The verification check is not available right now. Please try again later.",
    verifyFailed: "The verification check could not load. Refresh the page and try again.",
    tooMany: "Too many attempts from your connection. Please wait a few minutes and try again.",
    fixFields: "Please check the highlighted fields.",
  },
  login: {
    title: "Sign in to PekanClip",
    email: "Email",
    password: "Password",
    submit: "Sign in",
    forgot: "Forgot your password?",
    noAccount: "No account yet?",
  },
  setPassword: {
    title: "Set your password",
    password: "New password",
    confirm: "Repeat the password",
    submit: "Save password",
    tooShort: "Your password must be at least 8 characters.",
    mismatch: "The two passwords do not match.",
    invalidLink: "This link is invalid, has expired or was already used. Ask for a new one from \"Forgot your password?\".",
    done: "Password saved. You can now sign in.",
  },
  forgot: {
    title: "Forgot your password?",
    lead: "Enter your email and we send you a link to set a new password.",
    submit: "Send link",
    sent: "If a PekanClip account uses this email, a link is on its way. It expires in 24 hours.",
  },
  home: {
    title: "Welcome",
    lead: "Your account is ready. Campaigns appear here once they open.",
    profile: "Your profile",
    country: "Country",
    language: "Language",
  },
  common: { loading: "Loading…", networkError: "Could not reach the server. Please try again.", back: "Back" },
};

export type Dictionary = typeof en;

const ms: Dictionary = {
  nav: { home: "Utama", login: "Log masuk", signup: "Daftar", terms: "Terma", privacy: "Privasi", logout: "Log keluar", language: "Bahasa" },
  footer: {
    operator: "PekanClip dijalankan oleh PekanGame, dikendalikan oleh LWF Group Sdn. Bhd. (202601038896), Malaysia.",
    youtubeTerms: "Terma Perkhidmatan YouTube",
    googlePrivacy: "Dasar Privasi Google",
  },
  landing: {
    title: "Clip kreator kami. Dibayar ikut view.",
    lead: "PekanClip membayar anda untuk klip pendek daripada kempen kreator PekanGame yang anda siarkan di akaun TikTok atau YouTube Shorts anda sendiri. Anda dapat kadar tetap bagi setiap 1,000 view klip anda.",
    how: "Cara ia berfungsi",
    steps: [
      ["Sertai kempen", "Setiap kempen ada brief, video sumber kreator, hashtag wajib dan kadar bagi setiap 1,000 view."],
      ["Siarkan klip anda", "Edit klip anda sendiri, siarkan secara awam di akaun yang disambung dengan hashtag kempen dan label promosi berbayar platform, kemudian hantar pautannya."],
      ["Dapat ikut view", "Kami baca view klip anda daripada API rasmi platform selama 30 hari dan mengkreditkan anda apabila ia bertambah, sehingga bajet kempen habis."],
      ["Dibayar bulanan", "Baki anda dibayar melalui pindahan bank setiap bulan apabila mencapai jumlah minimum."],
    ],
    rules: "Setiap klip mesti suntingan anda sendiri, mesti kekalkan hashtag dan label promosi berbayar, dan mesti kekal awam. View yang dibeli atau palsu akan menamatkan akaun anda.",
    closedTitle: "Pendaftaran dibuka tidak lama lagi",
    closedText: "PekanClip belum menerima pendaftaran. Kempen dibuka sebaik sambungan kami dengan TikTok dan YouTube diluluskan.",
    openCta: "Cipta akaun",
    loginCta: "Saya sudah ada akaun",
  },
  signup: {
    title: "Cipta akaun PekanClip anda",
    lead: "Tiada kata laluan lagi: kami emelkan pautan untuk menetapkannya, yang juga mengesahkan email anda.",
    displayName: "Nama paparan",
    email: "Email",
    phone: "Telefon (WhatsApp), dengan kod negara",
    country: "Negara tempat tinggal",
    language: "Bahasa untuk email",
    dob: "Tarikh lahir",
    dobHint: "PekanClip untuk mereka yang berumur 18 tahun ke atas.",
    acceptTerms: "Saya telah membaca dan menerima Terma PekanClip.",
    consent: "Saya bersetuju PekanGame memproses butiran saya di Malaysia, seperti yang diterangkan dalam Dasar Privasi, termasuk jika saya tinggal di negara lain.",
    submit: "Cipta akaun",
    sending: "Menghantar…",
    sentTitle: "Semak email anda",
    sentText: "Jika email ini boleh digunakan, kami telah menghantar pautan untuk menetapkan kata laluan. Buka dalam masa 24 jam. Tiada email? Semak folder spam.",
    closed: "Pendaftaran belum dibuka sekarang.",
    checking: "Menyemak pelayar anda…",
    verifyUnavailable: "Semakan pengesahan tidak tersedia sekarang. Sila cuba sebentar lagi.",
    verifyFailed: "Semakan pengesahan gagal dimuatkan. Muat semula halaman dan cuba lagi.",
    tooMany: "Terlalu banyak cubaan dari sambungan anda. Sila tunggu beberapa minit dan cuba lagi.",
    fixFields: "Sila semak ruangan yang ditanda.",
  },
  login: {
    title: "Log masuk ke PekanClip",
    email: "Email",
    password: "Kata laluan",
    submit: "Log masuk",
    forgot: "Lupa kata laluan?",
    noAccount: "Belum ada akaun?",
  },
  setPassword: {
    title: "Tetapkan kata laluan",
    password: "Kata laluan baharu",
    confirm: "Ulang kata laluan",
    submit: "Simpan kata laluan",
    tooShort: "Kata laluan mesti sekurang-kurangnya 8 aksara.",
    mismatch: "Kedua-dua kata laluan tidak sama.",
    invalidLink: "Pautan ini tidak sah, sudah tamat tempoh atau sudah digunakan. Minta pautan baharu melalui \"Lupa kata laluan?\".",
    done: "Kata laluan disimpan. Anda kini boleh log masuk.",
  },
  forgot: {
    title: "Lupa kata laluan?",
    lead: "Masukkan email anda dan kami hantar pautan untuk menetapkan kata laluan baharu.",
    submit: "Hantar pautan",
    sent: "Jika akaun PekanClip menggunakan email ini, pautan sedang dihantar. Ia tamat dalam 24 jam.",
  },
  home: {
    title: "Selamat datang",
    lead: "Akaun anda sudah sedia. Kempen akan dipaparkan di sini apabila dibuka.",
    profile: "Profil anda",
    country: "Negara",
    language: "Bahasa",
  },
  common: { loading: "Memuatkan…", networkError: "Tidak dapat menghubungi pelayan. Sila cuba lagi.", back: "Kembali" },
};

const id: Dictionary = {
  nav: { home: "Beranda", login: "Masuk", signup: "Daftar", terms: "Ketentuan", privacy: "Privasi", logout: "Keluar", language: "Bahasa" },
  footer: {
    operator: "PekanClip dijalankan oleh PekanGame, dioperasikan oleh LWF Group Sdn. Bhd. (202601038896), Malaysia.",
    youtubeTerms: "Persyaratan Layanan YouTube",
    googlePrivacy: "Kebijakan Privasi Google",
  },
  landing: {
    title: "Klip kreator kami. Dibayar sesuai views.",
    lead: "PekanClip membayar Anda untuk klip pendek dari kampanye kreator PekanGame yang Anda unggah di akun TikTok atau YouTube Shorts milik Anda sendiri. Anda mendapat tarif tetap untuk setiap 1.000 views klip Anda.",
    how: "Cara kerjanya",
    steps: [
      ["Ikuti kampanye", "Setiap kampanye punya brief, video sumber dari kreator, hashtag wajib, dan tarif per 1.000 views."],
      ["Unggah klip Anda", "Edit klip Anda sendiri, unggah secara publik di akun yang terhubung dengan hashtag kampanye dan label promosi berbayar dari platform, lalu kirim tautannya."],
      ["Dapat per views", "Kami membaca views klip Anda dari API resmi platform selama 30 hari dan mengkreditkan Anda saat bertambah, sampai anggaran kampanye habis."],
      ["Dibayar bulanan", "Saldo Anda dibayar lewat transfer bank setiap bulan setelah mencapai jumlah minimum."],
    ],
    rules: "Setiap klip harus hasil edit Anda sendiri, harus tetap memakai hashtag dan label promosi berbayar, dan harus tetap publik. Views yang dibeli atau palsu akan mengakhiri akun Anda.",
    closedTitle: "Pendaftaran segera dibuka",
    closedText: "PekanClip belum menerima pendaftaran. Kampanye dibuka setelah koneksi kami dengan TikTok dan YouTube disetujui.",
    openCta: "Buat akun",
    loginCta: "Saya sudah punya akun",
  },
  signup: {
    title: "Buat akun PekanClip Anda",
    lead: "Belum perlu kata sandi: kami kirim tautan lewat email untuk mengaturnya, sekaligus memverifikasi email Anda.",
    displayName: "Nama tampilan",
    email: "Email",
    phone: "Telepon (WhatsApp), dengan kode negara",
    country: "Negara tempat tinggal",
    language: "Bahasa untuk email",
    dob: "Tanggal lahir",
    dobHint: "PekanClip untuk usia 18 tahun ke atas.",
    acceptTerms: "Saya telah membaca dan menerima Ketentuan PekanClip.",
    consent: "Saya setuju PekanGame memproses data saya di Malaysia, seperti dijelaskan dalam Kebijakan Privasi, termasuk jika saya tinggal di negara lain.",
    submit: "Buat akun",
    sending: "Mengirim…",
    sentTitle: "Periksa email Anda",
    sentText: "Jika email ini dapat digunakan, kami telah mengirim tautan untuk mengatur kata sandi. Buka dalam 24 jam. Tidak ada email? Periksa folder spam.",
    closed: "Pendaftaran belum dibuka saat ini.",
    checking: "Memeriksa browser Anda…",
    verifyUnavailable: "Pemeriksaan verifikasi sedang tidak tersedia. Silakan coba lagi nanti.",
    verifyFailed: "Pemeriksaan verifikasi gagal dimuat. Muat ulang halaman dan coba lagi.",
    tooMany: "Terlalu banyak percobaan dari koneksi Anda. Tunggu beberapa menit lalu coba lagi.",
    fixFields: "Silakan periksa kolom yang ditandai.",
  },
  login: {
    title: "Masuk ke PekanClip",
    email: "Email",
    password: "Kata sandi",
    submit: "Masuk",
    forgot: "Lupa kata sandi?",
    noAccount: "Belum punya akun?",
  },
  setPassword: {
    title: "Atur kata sandi",
    password: "Kata sandi baru",
    confirm: "Ulangi kata sandi",
    submit: "Simpan kata sandi",
    tooShort: "Kata sandi minimal 8 karakter.",
    mismatch: "Kedua kata sandi tidak sama.",
    invalidLink: "Tautan ini tidak valid, sudah kedaluwarsa, atau sudah dipakai. Minta tautan baru lewat \"Lupa kata sandi?\".",
    done: "Kata sandi disimpan. Sekarang Anda bisa masuk.",
  },
  forgot: {
    title: "Lupa kata sandi?",
    lead: "Masukkan email Anda dan kami kirim tautan untuk mengatur kata sandi baru.",
    submit: "Kirim tautan",
    sent: "Jika ada akun PekanClip dengan email ini, tautan sedang dikirim. Berlaku 24 jam.",
  },
  home: {
    title: "Selamat datang",
    lead: "Akun Anda sudah siap. Kampanye akan muncul di sini setelah dibuka.",
    profile: "Profil Anda",
    country: "Negara",
    language: "Bahasa",
  },
  common: { loading: "Memuat…", networkError: "Tidak dapat terhubung ke server. Silakan coba lagi.", back: "Kembali" },
};

export const DICTIONARIES: Record<Locale, Dictionary> = { ms, id, en };

export function dictionary(locale: Locale): Dictionary {
  return DICTIONARIES[locale];
}

/** Countries offered at sign-up (ISO 3166 alpha-2). Malaysia and Indonesia first (ADR-148 decision 8). */
export const COUNTRIES: { code: string; name: string }[] = [
  { code: "MY", name: "Malaysia" },
  { code: "ID", name: "Indonesia" },
  { code: "SG", name: "Singapore" },
  { code: "BN", name: "Brunei" },
  { code: "PH", name: "Philippines" },
  { code: "TH", name: "Thailand" },
  { code: "VN", name: "Vietnam" },
];
