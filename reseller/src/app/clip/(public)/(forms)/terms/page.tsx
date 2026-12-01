import LegalPage from "@/components/clip/LegalPage";
import { termsDoc } from "@/lib/clip/legal";
import { serverLocale } from "@/lib/clip/server-locale";

export default async function ClipTermsPage() {
  return <LegalPage doc={termsDoc(await serverLocale())} />;
}
