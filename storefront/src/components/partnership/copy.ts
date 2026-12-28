import type { FaqEntry } from "@/lib/faq-json-ld";

/** `/partnership`'s words. Every amount, tier and document kind comes from the API, never from here. */

/** The document kinds sign-up asks for (`PartnerApplicationDocuments::REQUIRED`), in a reader's words. */
const DOCUMENTS: Record<string, { title: string; hint?: string }> = {
  ic_front: { title: "MyKad, front", hint: "A clear photo or scan." },
  ic_back: { title: "MyKad, back", hint: "A clear photo or scan." },
  ssm: { title: "SSM certificate", hint: "Your company's registration certificate." },
  bank_statement: { title: "Bank statement", hint: "One or two recent months. You may black out the transactions." },
};

/** A kind added later still shows, by its own name, until it gets words here. */
export function documentCopy(kind: string): { title: string; hint?: string } {
  return DOCUMENTS[kind] ?? { title: kind.replaceAll("_", " ").replace(/^./, (c) => c.toUpperCase()) };
}

export const ORDER_WAYS = [
  { title: "Partner portal", body: "Pick a package, check the player ID and confirm. Ready as soon as your account opens." },
  { title: "WhatsApp bot", body: "Order from your own WhatsApp group with your staff in it. Ask us to link the group." },
  { title: "API", body: "Connect your own website or bot. API keys open once we have reviewed your documents." },
];

export const STEPS = [
  { title: "Create your account", body: "Your name, email, WhatsApp number and a password. Then confirm your email." },
  { title: "Add your details", body: "Your address, and the business address if you sign up as a company." },
  { title: "Upload your documents", body: "Only the ones listed above. They are stored privately." },
  { title: "Choose a tier and pay", body: "Your account opens when the payment is confirmed. Sign in and order." },
];

/** The page's Malay part: people search for this in Malay. It repeats what the English part says, and adds no fact. */
export const MALAY = {
  title: "Cara jadi reseller top up game di Malaysia",
  body: [
    "Buat akaun, sahkan email, isi maklumat dan muat naik dokumen. Kemudian pilih tier dan buat bayaran pertama. Akaun anda dibuka selepas bayaran disahkan.",
    "Bayaran pertama bukan yuran. Semuanya masuk ke Purchase Balance untuk anda buat order. Tiada yuran pendaftaran dan tiada yuran bulanan.",
  ],
  question: "Boleh jadi reseller top up game tanpa modal?",
  answer: "Tidak. Anda perlu buat bayaran pertama ikut tier yang dipilih. Duit itu menjadi baki untuk order anda.",
};

export const FAQ: FaqEntry[] = [
  {
    question: "Is the first payment a fee?",
    answer:
      "No. All of it becomes your Purchase Balance, and you spend it on orders. The payment method may add its own charge, which you see before you pay. There is no joining fee and no monthly fee.",
  },
  {
    question: "Do I need a registered company?",
    answer: "No. You can sign up as an individual with your MyKad, or as a company registered with SSM. Sign-up is for Malaysia only.",
  },
  {
    question: "Which games can I resell?",
    answer: "Every game and package on the reseller price list. It shows the price for each tier.",
  },
  {
    question: "Do you have a game top up API for resellers?",
    answer:
      "Yes. You can connect your own website or bot. API keys open once we have reviewed your documents. You can also order from the partner portal without any code.",
  },
  {
    question: "What happens if an order fails?",
    answer: "The full amount goes back to your Purchase Balance automatically. You can order again straight away.",
  },
  {
    question: "Can I withdraw my balance?",
    answer: "No. The balance is for ordering on PekanGame. What is left is refunded only if your account is closed.",
  },
  {
    question: "Can I change tier later?",
    answer: "The tier you pay for at sign-up stays with your account. Message us if your orders grow and you want another one.",
  },
  {
    question: "What if I stop ordering?",
    answer:
      "An account with no orders and no added balance for a while is paused until you ask us to open it again. Your balance is kept.",
  },
];
