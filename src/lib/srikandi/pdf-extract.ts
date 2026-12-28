import { execFile } from "child_process";
import { promisify } from "util";

const execFileAsync = promisify(execFile);
const MAX_EXTRACTED_CHARS = 100_000;

/**
 * Mengekstrak teks UTF-8 dari berkas PDF lokal menggunakan pdftotext (Poppler).
 * Menggunakan execFile tanpa shell untuk mencegah command injection.
 */
export async function extractPdfTextFromFile(
  absFilePath: string
): Promise<string | null> {
  try {
    const { stdout } = await execFileAsync(
      "pdftotext",
      ["-enc", "UTF-8", absFilePath, "-"],
      {
        timeout: 15000,
        maxBuffer: 5 * 1024 * 1024,
      }
    );
    const cleaned = stdout
      .replace(/\r\n/g, "\n")
      .replace(/[ \t]+/g, " ")
      .replace(/\n{3,}/g, "\n\n")
      .trim();

    if (!cleaned) return null;
    return cleaned.slice(0, MAX_EXTRACTED_CHARS);
  } catch {
    return null;
  }
}
