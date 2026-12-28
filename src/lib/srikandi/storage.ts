import crypto from "crypto";
import path from "path";

export const MAX_SRIKANDI_PDF_BYTES = 25 * 1024 * 1024; // 25 MB

export function getSrikandiStorageRoot(): string {
  return path.resolve(process.cwd(), "storage", "srikandi");
}

export function sanitizeProfileCode(profileCode: string): string {
  const trimmed = (profileCode || "default").trim();
  if (!/^[a-zA-Z0-9_-]{1,60}$/.test(trimmed)) {
    throw new Error(
      "Kode profil hanya boleh berisi huruf, angka, garis bawah, atau tanda hubung (1-60 karakter)."
    );
  }
  return trimmed;
}

export function getSrikandiSessionPath(
  ownerUserId: number,
  profileCode: string
): string {
  const safeCode = sanitizeProfileCode(profileCode);
  return path.join(
    getSrikandiStorageRoot(),
    "sessions",
    `user_${ownerUserId}_${safeCode}.enc`
  );
}

export function getSrikandiUserFilesDir(
  ownerUserId: number,
  profileCode: string
): string {
  const safeCode = sanitizeProfileCode(profileCode);
  return path.join(
    getSrikandiStorageRoot(),
    "files",
    `user_${ownerUserId}`,
    safeCode
  );
}

/**
 * Memastikan path file lampiran milik user berada di dalam direktori user tersebut.
 */
export function resolveSafeSrikandiFilePath(
  ownerUserId: number,
  relativeStoragePath: string
): string | null {
  const expectedPrefix = `storage/srikandi/files/user_${ownerUserId}/`;
  if (
    !relativeStoragePath ||
    !relativeStoragePath.startsWith(expectedPrefix) ||
    relativeStoragePath.includes("..") ||
    relativeStoragePath.includes("\\")
  ) {
    return null;
  }

  const userRoot = path.resolve(
    getSrikandiStorageRoot(),
    "files",
    `user_${ownerUserId}`
  );
  const resolved = path.resolve(process.cwd(), relativeStoragePath);
  if (!resolved.startsWith(userRoot + path.sep)) {
    return null;
  }
  return resolved;
}

export function isValidSrikandiPdf(buf: Buffer): boolean {
  if (buf.length < 5 || buf.length > MAX_SRIKANDI_PDF_BYTES) return false;
  return buf.subarray(0, 5).toString("ascii") === "%PDF-";
}

export function sha256Hex(buf: Buffer): string {
  return crypto.createHash("sha256").update(buf).digest("hex");
}

/**
 * Menghasilkan kunci deduplikasi 64-hex untuk setiap dokumen hasil scrape.
 */
export function computeExternalKey(input: {
  detailUrl?: string | null;
  moduleSource: string;
  nomorNaskah: string;
  tanggalRaw?: string | null;
  perihal: string;
}): string {
  const basis = input.detailUrl?.trim()
    ? `url:${input.moduleSource}:${input.detailUrl.trim()}`
    : `meta:${input.moduleSource}:${input.nomorNaskah.trim()}:${(input.tanggalRaw ?? "").trim()}:${input.perihal.trim()}`;
  return crypto.createHash("sha256").update(basis, "utf8").digest("hex");
}

/**
 * Menyaring baris artefak filter/header tabel UI SRIKANDI agar tidak masuk database.
 */
export function isUiFilterArtifact(row: {
  nomorNaskah?: string | null;
  statusSrikandi?: string | null;
  perihal?: string | null;
  detailUrl?: string | null;
}): boolean {
  const status = (row.statusSrikandi ?? "").trim().toLowerCase();
  const nomor = (row.nomorNaskah ?? "").trim();
  const perihal = (row.perihal ?? "").trim();
  const url = (row.detailUrl ?? "").trim();

  if (status === "cari status" || status === "cari status baca") {
    return true;
  }
  if (!nomor && !perihal && !url) {
    return true;
  }
  return false;
}

/**
 * Mengekstrak URL file S3 SRIKANDI unik dari payload JSON API yang diintersepsi.
 */
export function extractS3UrlsFromApiPayloads(payloads: unknown[]): string[] {
  if (!payloads || payloads.length === 0) return [];
  const raw = JSON.stringify(payloads);
  const matches = raw.match(/https:\/\/s3\.arsip\.go\.id\/[^\s"\\]+/g) ?? [];
  return Array.from(new Set(matches));
}

/**
 * Mengambil nilai ringkasan isi dari field DOM atau payload API detail.
 */
export function pickIsiRingkas(
  domFields: Record<string, string>,
  fallback?: string | null
): string | null {
  const candidates = [
    domFields["Isi Ringkas"],
    domFields["Ringkasan"],
    domFields["Hal"],
    domFields["Perihal"],
    fallback ?? "",
  ];
  const found = candidates.find((c) => c && c.trim().length > 0);
  return found ? found.trim().slice(0, 5000) : null;
}

