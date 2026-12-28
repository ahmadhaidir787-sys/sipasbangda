const FORMULA_PREFIXES = ["=", "+", "-", "@", "\t", "\r"];

/**
 * Mengamankan nilai sel CSV dari formula injection Excel dan melakukan escaping RFC 4180.
 */
export function formatSrikandiCsvCell(value: string | number | null | undefined): string {
  let str = value == null ? "" : String(value);
  if (str.length > 0 && FORMULA_PREFIXES.includes(str[0])) {
    str = `'${str}`;
  }
  const escaped = str.replace(/"/g, '""');
  return `"${escaped}"`;
}

export interface SrikandiCsvRow {
  nomorNaskah: string;
  tanggal: string;
  moduleSource: string;
  perihal: string;
  pengirim: string;
  penerima: string;
  statusSrikandi: string;
  profileLabel: string;
  attachmentCount: number;
  hasExtractedText: boolean;
  detailUrl: string;
  scrapedAt: string;
}

/**
 * Menyusun konten CSV UTF-8 dengan BOM agar terbaca rapi di Microsoft Excel.
 */
export function buildSrikandiCsv(rows: SrikandiCsvRow[]): string {
  const headers = [
    "No",
    "Nomor Naskah",
    "Tanggal",
    "Modul",
    "Perihal",
    "Pengirim",
    "Penerima",
    "Status Terkini",
    "Profil",
    "Jumlah Lampiran",
    "Teks PDF Terindeks",
    "URL Detail",
    "Waktu Sinkron",
  ];

  const lines: string[] = [headers.map(formatSrikandiCsvCell).join(",")];
  rows.forEach((r, idx) => {
    lines.push(
      [
        idx + 1,
        r.nomorNaskah,
        r.tanggal,
        r.moduleSource,
        r.perihal,
        r.pengirim,
        r.penerima,
        r.statusSrikandi,
        r.profileLabel,
        r.attachmentCount,
        r.hasExtractedText ? "Ya" : "Tidak",
        r.detailUrl,
        r.scrapedAt,
      ]
        .map(formatSrikandiCsvCell)
        .join(",")
    );
  });

  return "\uFEFF" + lines.join("\r\n");
}
