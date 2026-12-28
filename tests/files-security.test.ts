import { describe, expect, it } from "vitest";
import {
  isValidPdfBuffer,
  resolveSafeUploadPath,
  sanitizeDownloadFilename,
} from "../src/lib/files";

describe("File Archive Security", () => {
  it("menolak path traversal dan path di luar storage/uploads", () => {
    expect(resolveSafeUploadPath("storage/uploads/abc.pdf")).not.toBeNull();
    expect(resolveSafeUploadPath("storage/uploads/../secret.txt")).toBeNull();
    expect(resolveSafeUploadPath("storage/uploads/..\\secret.txt")).toBeNull();
    expect(resolveSafeUploadPath("/etc/passwd")).toBeNull();
    expect(resolveSafeUploadPath("storage/uploads-malicious/a.pdf")).toBeNull();
  });

  it("memvalidasi magic bytes PDF dan membersihkan nama file unduhan", () => {
    expect(isValidPdfBuffer(Buffer.from("%PDF-1.7\n..."))).toBe(true);
    expect(isValidPdfBuffer(Buffer.from("<html><script>alert(1)</script></html>"))).toBe(
      false
    );
    expect(sanitizeDownloadFilename("../../evil name?.pdf")).toBe("evil_name_.pdf");
  });
});
