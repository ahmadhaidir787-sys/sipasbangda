import crypto from "crypto";
import path from "path";

export const MAX_UPLOAD_BYTES = 10 * 1024 * 1024; // 10 MB

export function getUploadsRoot(): string {
  return path.resolve(process.cwd(), "storage", "uploads");
}

export function isValidPdfBuffer(buf: Buffer): boolean {
  if (buf.length < 5 || buf.length > MAX_UPLOAD_BYTES) return false;
  return buf.subarray(0, 5).toString("ascii") === "%PDF-";
}

export function sha256Hex(buf: Buffer): string {
  return crypto.createHash("sha256").update(buf).digest("hex");
}

export function sanitizeDownloadFilename(originalName: string): string {
  const base = path.basename(originalName || "dokumen.pdf");
  const cleaned = base.replace(/[^A-Za-z0-9._-]/g, "_");
  return cleaned || "dokumen.pdf";
}

export function resolveSafeUploadPath(relativeStoragePath: string): string | null {
  if (
    !relativeStoragePath ||
    !relativeStoragePath.startsWith("storage/uploads/") ||
    relativeStoragePath.includes("..") ||
    relativeStoragePath.includes("\\")
  ) {
    return null;
  }

  const uploadsRoot = getUploadsRoot();
  const resolved = path.resolve(process.cwd(), relativeStoragePath);
  if (!resolved.startsWith(uploadsRoot + path.sep)) {
    return null;
  }
  return resolved;
}
