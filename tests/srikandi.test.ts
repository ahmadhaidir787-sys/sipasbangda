import { describe, expect, it, beforeAll } from "vitest";
import {
  decryptSessionJson,
  encryptSessionJson,
} from "../src/lib/srikandi/crypto";
import {
  buildSrikandiCsv,
  formatSrikandiCsvCell,
} from "../src/lib/srikandi/export";
import { extractPdfTextFromFile } from "../src/lib/srikandi/pdf-extract";
import {
  getSyncQueueStatus,
  isProfileSyncing,
  releaseProfileLock,
  runWithChromiumSlot,
  tryAcquireProfileLock,
} from "../src/lib/srikandi/queue";
import {
  computeExternalKey,
  extractS3UrlsFromApiPayloads,
  getSrikandiSessionPath,
  isUiFilterArtifact,
  isValidSrikandiPdf,
  pickIsiRingkas,
  resolveSafeSrikandiFilePath,
  sanitizeProfileCode,
} from "../src/lib/srikandi/storage";

beforeAll(() => {
  process.env.SRIKANDI_SESSION_KEY = "unit-test-srikandi-key-material";
});

describe("Srikandi Crypto & Session Isolation", () => {
  it("mengenkripsi dan mendekripsi storageState dengan AES-256-GCM", () => {
    const sample = JSON.stringify({ cookies: [{ name: "sid", value: "abc" }] });
    const enc = encryptSessionJson(sample);
    expect(enc.startsWith("v1:")).toBe(true);
    expect(decryptSessionJson(enc)).toBe(sample);
  });

  it("menolak payload sesi yang dimodifikasi", () => {
    const enc = encryptSessionJson('{"ok":true}');
    const parts = enc.split(":");
    parts[3] = Buffer.from("tampered").toString("base64");
    expect(() => decryptSessionJson(parts.join(":"))).toThrow();
  });

  it("memvalidasi profileCode dan mengisolasi path sesi per user", () => {
    expect(sanitizeProfileCode("tu_supd-2")).toBe("tu_supd-2");
    expect(() => sanitizeProfileCode("../etc/passwd")).toThrow();
    const p1 = getSrikandiSessionPath(10, "default");
    const p2 = getSrikandiSessionPath(20, "default");
    expect(p1).not.toBe(p2);
    expect(p1).toContain("user_10_default.enc");
  });

  it("mencegah akses lintas user dan path traversal pada lampiran", () => {
    const valid = resolveSafeSrikandiFilePath(
      7,
      "storage/srikandi/files/user_7/default/doc_1.pdf"
    );
    expect(valid).not.toBeNull();

    const crossUser = resolveSafeSrikandiFilePath(
      7,
      "storage/srikandi/files/user_8/default/doc_1.pdf"
    );
    expect(crossUser).toBeNull();

    const traversal = resolveSafeSrikandiFilePath(
      7,
      "storage/srikandi/files/user_7/../../.env"
    );
    expect(traversal).toBeNull();
  });
});

describe("Srikandi PDF, Deduplikasi & Filter Artefak UI", () => {
  it("memvalidasi header %PDF- dan menolak HTML error", () => {
    expect(isValidSrikandiPdf(Buffer.from("%PDF-1.7\n..."))).toBe(true);
    expect(isValidSrikandiPdf(Buffer.from("<div style='color:red'>Error</div>"))).toBe(false);
    expect(isValidSrikandiPdf(Buffer.alloc(0))).toBe(false);
  });

  it("menghasilkan external_key 64-hex yang konsisten", () => {
    const k1 = computeExternalKey({
      detailUrl: "https://srikandi.arsip.go.id/detail?id=123",
      moduleSource: "surat_masuk",
      nomorNaskah: "001/BANGDA",
      perihal: "Tes",
    });
    const k2 = computeExternalKey({
      detailUrl: "https://srikandi.arsip.go.id/detail?id=123",
      moduleSource: "surat_masuk",
      nomorNaskah: "001/BANGDA",
      perihal: "Tes",
    });
    expect(k1).toHaveLength(64);
    expect(k1).toBe(k2);
  });

  it("menyaring artefak filter tabel UI SRIKANDI", () => {
    expect(
      isUiFilterArtifact({
        nomorNaskah: "",
        statusSrikandi: "Cari Status",
        perihal: "",
        detailUrl: "",
      })
    ).toBe(true);
    expect(
      isUiFilterArtifact({
        nomorNaskah: "",
        statusSrikandi: "Cari Status Baca",
      })
    ).toBe(true);
    expect(
      isUiFilterArtifact({
        nomorNaskah: "100.4.3/123/Bangda",
        statusSrikandi: "SETUJU",
        perihal: "Undangan Rapat",
      })
    ).toBe(false);
  });

  it("mengekstrak URL S3 unik dari payload JSON API dan memilih isi ringkas", () => {
    const urls = extractS3UrlsFromApiPayloads([
      {
        file: "https://s3.arsip.go.id/bucket/a.pdf",
        nested: { dup: "https://s3.arsip.go.id/bucket/a.pdf", b: "https://s3.arsip.go.id/bucket/b.pdf" },
      },
    ]);
    expect(urls).toEqual([
      "https://s3.arsip.go.id/bucket/a.pdf",
      "https://s3.arsip.go.id/bucket/b.pdf",
    ]);

    expect(pickIsiRingkas({ Ringkasan: "Ringkasan naskah" })).toBe("Ringkasan naskah");
    expect(pickIsiRingkas({}, "Fallback isi")).toBe("Fallback isi");
    expect(pickIsiRingkas({})).toBeNull();
  });
});

describe("Srikandi Queue Lock & Ekstraksi PDF", () => {
  it("mencegah sinkronisasi ganda pada profil yang sama", () => {
    expect(isProfileSyncing(999)).toBe(false);
    expect(tryAcquireProfileLock(999)).toBe(true);
    expect(isProfileSyncing(999)).toBe(true);
    expect(tryAcquireProfileLock(999)).toBe(false);
    releaseProfileLock(999);
    expect(isProfileSyncing(999)).toBe(false);
  });

  it("membatasi concurrency browser Chromium sesuai slot", async () => {
    process.env.SRIKANDI_MAX_CONCURRENT_BROWSERS = "2";
    let peak = 0;
    let active = 0;

    await Promise.all(
      [1, 2, 3, 4].map(() =>
        runWithChromiumSlot(async () => {
          active++;
          peak = Math.max(peak, active);
          await new Promise((r) => setTimeout(r, 20));
          active--;
        })
      )
    );

    expect(peak).toBeLessThanOrEqual(2);
    expect(getSyncQueueStatus().activeBrowsers).toBe(0);
  });

  it("mengembalikan null secara aman jika berkas PDF tidak ada atau tidak valid", async () => {
    const res = await extractPdfTextFromFile("/tmp/tidak-ada-srikandi.pdf");
    expect(res).toBeNull();
  });
});

describe("Srikandi Ekspor CSV Aman", () => {
  it("mencegah CSV formula injection dan melakukan escaping kutip ganda", () => {
    expect(formatSrikandiCsvCell("=CMD('calc')")).toBe(`"'=CMD('calc')"`);
    expect(formatSrikandiCsvCell("+SUM(A1:A2)")).toBe(`"'+SUM(A1:A2)"`);
    expect(formatSrikandiCsvCell('Perihal "Penting"')).toBe(
      `"Perihal ""Penting"""`
    );
  });

  it("menyusun CSV UTF-8 dengan BOM dan header lengkap", () => {
    const csv = buildSrikandiCsv([
      {
        nomorNaskah: "100.4.3/001/Bangda",
        tanggal: "2026-12-28",
        moduleSource: "verifikasi_naskah",
        perihal: "Rancangan Permendagri",
        pengirim: "PUU Bangda",
        penerima: "Dirjen",
        statusSrikandi: "SETUJU",
        profileLabel: "Akun Pribadi",
        attachmentCount: 1,
        hasExtractedText: true,
        detailUrl: "https://srikandi.arsip.go.id/detail?id=1",
        scrapedAt: "2026-12-28T07:00:00.000Z",
      },
    ]);
    expect(csv.startsWith("\uFEFF")).toBe(true);
    expect(csv).toContain('"Nomor Naskah"');
    expect(csv).toContain('"100.4.3/001/Bangda"');
    expect(csv).toContain('"Ya"');
  });
});
