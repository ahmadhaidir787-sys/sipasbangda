import type { Prisma } from "@prisma/client";

export function padAgendaNumber(num: number | bigint, width = 4): string {
  return String(num).padStart(width, "0");
}

export function unitShortCode(unitCode: string): string {
  return unitCode.replace(/^DIT_/, "").replace(/[^A-Z0-9]/g, "").slice(0, 10) || "ULA";
}

export function formatAgendaSuratMasuk(urutan: number | bigint, tahun: number): string {
  return `${padAgendaNumber(urutan)}/L/${tahun}`;
}

export function formatAgendaSesditjen(urutan: number | bigint, tahun: number): string {
  return `${padAgendaNumber(urutan)}/SET/L/${tahun}`;
}

export function formatAgendaSuratKeluar(
  urutan: number | bigint,
  unitCode: string,
  tahun: number
): string {
  return `SK/${unitShortCode(unitCode)}/${padAgendaNumber(urutan)}/${tahun}`;
}

export function formatNomorDisposisiInternal(
  urutan: number | bigint,
  unitCode: string,
  tahun: number
): string {
  return `${padAgendaNumber(urutan)}/SET/${unitShortCode(unitCode)}/${tahun}`;
}

export async function nextSuratMasukSequence(
  tx: Prisma.TransactionClient,
  tahun: number
): Promise<{ urutan: bigint; nomorAgenda: string }> {
  await tx.$executeRaw`
    INSERT INTO nomor_agenda_sequences (jenis_agenda, tahun, last_number)
    VALUES ('SM', ${tahun}, 1)
    ON DUPLICATE KEY UPDATE last_number = last_number + 1
  `;
  const row = await tx.nomor_agenda_sequences.findUniqueOrThrow({
    where: { jenis_agenda_tahun: { jenis_agenda: "SM", tahun } },
  });
  return {
    urutan: row.last_number,
    nomorAgenda: formatAgendaSuratMasuk(row.last_number, tahun),
  };
}

export async function nextSesditjenSequence(
  tx: Prisma.TransactionClient,
  tahun: number
): Promise<{ urutan: bigint; nomorAgendaSesditjen: string }> {
  await tx.$executeRaw`
    INSERT INTO pimpinan_agenda_sequences (unit_code, tahun, last_number)
    VALUES ('SES', ${tahun}, 1)
    ON DUPLICATE KEY UPDATE last_number = last_number + 1
  `;
  const row = await tx.pimpinan_agenda_sequences.findUniqueOrThrow({
    where: { unit_code_tahun: { unit_code: "SES", tahun } },
  });
  return {
    urutan: row.last_number,
    nomorAgendaSesditjen: formatAgendaSesditjen(row.last_number, tahun),
  };
}

export async function nextSuratKeluarSequence(
  tx: Prisma.TransactionClient,
  unitCode: string,
  tahun: number
): Promise<{ urutan: bigint; nomorAgenda: string }> {
  const code = unitCode.slice(0, 50);
  await tx.$executeRaw`
    INSERT INTO surat_keluar_sequences (unit_code, tahun, last_number)
    VALUES (${code}, ${tahun}, 1)
    ON DUPLICATE KEY UPDATE last_number = last_number + 1
  `;
  const row = await tx.surat_keluar_sequences.findUniqueOrThrow({
    where: { unit_code_tahun: { unit_code: code, tahun } },
  });
  return {
    urutan: row.last_number,
    nomorAgenda: formatAgendaSuratKeluar(row.last_number, code, tahun),
  };
}

export async function nextDisposisiInternalSequence(
  tx: Prisma.TransactionClient,
  unitCode: string,
  tahun: number
): Promise<string> {
  const key = `DISP_${unitShortCode(unitCode)}`.slice(0, 20);
  await tx.$executeRaw`
    INSERT INTO pimpinan_agenda_sequences (unit_code, tahun, last_number)
    VALUES (${key}, ${tahun}, 1)
    ON DUPLICATE KEY UPDATE last_number = last_number + 1
  `;
  const row = await tx.pimpinan_agenda_sequences.findUniqueOrThrow({
    where: { unit_code_tahun: { unit_code: key, tahun } },
  });
  return formatNomorDisposisiInternal(row.last_number, unitCode, tahun);
}
