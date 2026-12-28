import crypto from "crypto";

/**
 * Mengambil kunci AES-256 (32 byte) dari environment variable.
 * Menggunakan SRIKANDI_SESSION_KEY atau fallback ke AUTH_SECRET.
 */
function getEncryptionKey(): Buffer {
  const raw =
    process.env.SRIKANDI_SESSION_KEY?.trim() ||
    process.env.AUTH_SECRET?.trim() ||
    process.env.SESSION_SECRET?.trim();

  if (!raw) {
    throw new Error(
      "SRIKANDI_SESSION_KEY atau AUTH_SECRET belum dikonfigurasi pada environment."
    );
  }
  return crypto.createHash("sha256").update(raw, "utf8").digest();
}

/**
 * Mengenkripsi JSON storageState Playwright menggunakan AES-256-GCM.
 */
export function encryptSessionJson(plaintext: string): string {
  const key = getEncryptionKey();
  const iv = crypto.randomBytes(12);
  const cipher = crypto.createCipheriv("aes-256-gcm", key, iv);
  const encrypted = Buffer.concat([
    cipher.update(plaintext, "utf8"),
    cipher.final(),
  ]);
  const tag = cipher.getAuthTag();
  return [
    "v1",
    iv.toString("base64"),
    tag.toString("base64"),
    encrypted.toString("base64"),
  ].join(":");
}

/**
 * Mendekripsi payload sesi terenkripsi AES-256-GCM menjadi string JSON.
 */
export function decryptSessionJson(payload: string): string {
  const parts = payload.trim().split(":");
  if (parts.length !== 4 || parts[0] !== "v1") {
    throw new Error("Format payload sesi terenkripsi tidak valid.");
  }
  const [, ivB64, tagB64, dataB64] = parts;
  const key = getEncryptionKey();
  const iv = Buffer.from(ivB64, "base64");
  const tag = Buffer.from(tagB64, "base64");
  const encrypted = Buffer.from(dataB64, "base64");

  const decipher = crypto.createDecipheriv("aes-256-gcm", key, iv);
  decipher.setAuthTag(tag);
  const decrypted = Buffer.concat([
    decipher.update(encrypted),
    decipher.final(),
  ]);
  return decrypted.toString("utf8");
}
