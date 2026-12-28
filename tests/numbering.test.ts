import { describe, expect, it } from "vitest";
import {
  formatAgendaSesditjen,
  formatAgendaSuratKeluar,
  formatAgendaSuratMasuk,
  formatNomorDisposisiInternal,
  padAgendaNumber,
  unitShortCode,
} from "../src/lib/numbering";

describe("Numbering Formatters", () => {
  it("memformat nomor agenda surat masuk dan sesditjen sesuai standar", () => {
    expect(padAgendaNumber(1)).toBe("0001");
    expect(formatAgendaSuratMasuk(12, 2026)).toBe("0012/L/2026");
    expect(formatAgendaSesditjen(5, 2026)).toBe("0005/SET/L/2026");
  });

  it("memformat nomor agenda surat keluar dan disposisi internal per unit", () => {
    expect(unitShortCode("DIT_SUPD1")).toBe("SUPD1");
    expect(formatAgendaSuratKeluar(3, "DIT_SUPD1", 2026)).toBe("SK/SUPD1/0003/2026");
    expect(formatNomorDisposisiInternal(7, "DIT_SUPD1", 2026)).toBe(
      "0007/SET/SUPD1/2026"
    );
  });
});
