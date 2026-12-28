import fs from "fs/promises";
import path from "path";
import { chromium, type BrowserContext } from "playwright";
import { prisma } from "@/lib/prisma";
import { decryptSessionJson, encryptSessionJson } from "./crypto";
import { extractPdfTextFromFile } from "./pdf-extract";
import {
  releaseProfileLock,
  runWithChromiumSlot,
  tryAcquireProfileLock,
} from "./queue";
import {
  computeExternalKey,
  extractS3UrlsFromApiPayloads,
  getSrikandiSessionPath,
  getSrikandiUserFilesDir,
  isUiFilterArtifact,
  isValidSrikandiPdf,
  pickIsiRingkas,
  sha256Hex,
} from "./storage";

export const SRIKANDI_BASE_URL =
  process.env.SRIKANDI_BASE_URL?.trim() || "https://srikandi.arsip.go.id";

export const SRIKANDI_MODULE_ROUTES: Record<string, string> = {
  verifikasi_naskah: "/pembuatan-naskah-keluar/verifikasi-naskah",
  surat_masuk: "/penerimaan-naskah-masuk/naskah-dinas-masuk",
  surat_keluar: "/naskah-keluar",
  disposisi: "/penerimaan-naskah-masuk/disposisi",
};

export interface ScrapedRow {
  nomorNaskah: string;
  tanggalRaw: string;
  pengirim: string;
  penerima: string;
  perihal: string;
  sifatNaskah: string;
  statusSrikandi: string;
  detailUrl: string;
}

async function loadStorageState(
  ownerUserId: number,
  profileCode: string
): Promise<Parameters<BrowserContext["storageState"]> extends never ? never : Record<string, unknown> | null> {
  const sessionPath = getSrikandiSessionPath(ownerUserId, profileCode);
  try {
    const encrypted = await fs.readFile(sessionPath, "utf8");
    const jsonStr = decryptSessionJson(encrypted);
    return JSON.parse(jsonStr) as Record<string, unknown>;
  } catch {
    return null;
  }
}

async function saveStorageState(
  ownerUserId: number,
  profileCode: string,
  state: unknown
): Promise<string> {
  const sessionPath = getSrikandiSessionPath(ownerUserId, profileCode);
  await fs.mkdir(path.dirname(sessionPath), { recursive: true });
  const encrypted = encryptSessionJson(JSON.stringify(state));
  await fs.writeFile(sessionPath, encrypted, { mode: 0o600 });
  return sessionPath;
}

/**
 * Memeriksa apakah sesi tersimpan milik user masih valid di portal SRIKANDI.
 */
export async function checkSrikandiSession(
  ownerUserId: number,
  profileCode: string
): Promise<{ valid: boolean; reason: string; currentUrl?: string }> {
  const storageState = await loadStorageState(ownerUserId, profileCode);
  if (!storageState) {
    await prisma.srikandi_profiles.updateMany({
      where: { owner_user_id: BigInt(ownerUserId), profile_code: profileCode },
      data: { session_status: "EXPIRED", last_checked_at: new Date() },
    });
    return { valid: false, reason: "File sesi terenkripsi belum tersedia." };
  }

  const browser = await chromium.launch({ headless: true });
  try {
    const context = await browser.newContext({
      storageState: storageState as never,
    });
    const page = await context.newPage();
    await page.goto(`${SRIKANDI_BASE_URL}/beranda`, {
      waitUntil: "domcontentloaded",
      timeout: 30000,
    });
    await page.waitForTimeout(2000);

    const currentUrl = page.url();
    const isLogin =
      currentUrl.includes("/login") ||
      (!currentUrl.includes("/profile") &&
        (await page.locator('input[type="password"] >> visible=true').count()) > 0);

    const status = isLogin ? "EXPIRED" : "VALID";
    await prisma.srikandi_profiles.updateMany({
      where: { owner_user_id: BigInt(ownerUserId), profile_code: profileCode },
      data: { session_status: status, last_checked_at: new Date() },
    });

    return {
      valid: !isLogin,
      reason: isLogin
        ? "Sesi kedaluwarsa (redirect ke halaman login). Jalankan interactive-seed."
        : "Sesi aktif.",
      currentUrl,
    };
  } finally {
    await browser.close();
  }
}

/**
 * Membuka browser interaktif agar user dapat login manual (CAPTCHA/OTP)
 * dan menyimpan sesi terenkripsi untuk sinkronisasi berikutnya.
 */
export async function seedInteractiveSrikandiSession(
  ownerUserId: number,
  profileCode: string,
  timeoutSeconds = 180
): Promise<{ success: boolean; sessionPath?: string; reason: string }> {
  const browser = await chromium.launch({ headless: false });
  try {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto(`${SRIKANDI_BASE_URL}/login`, {
      waitUntil: "domcontentloaded",
      timeout: 30000,
    });

    const deadline = Date.now() + timeoutSeconds * 1000;
    let loggedIn = false;
    while (Date.now() < deadline) {
      const url = page.url();
      const hasPasswordInput =
        (await page.locator('input[type="password"]').count()) > 0;
      if (!url.includes("/login") && !hasPasswordInput) {
        loggedIn = true;
        break;
      }
      await page.waitForTimeout(1500);
    }

    if (!loggedIn) {
      return {
        success: false,
        reason: `Timeout menunggu login manual (${timeoutSeconds} detik).`,
      };
    }

    const state = await context.storageState();
    const sessionPath = await saveStorageState(ownerUserId, profileCode, state);

    await prisma.srikandi_profiles.updateMany({
      where: { owner_user_id: BigInt(ownerUserId), profile_code: profileCode },
      data: { session_status: "VALID", last_checked_at: new Date() },
    });

    return { success: true, sessionPath, reason: "Sesi berhasil disimpan." };
  } finally {
    await browser.close();
  }
}

/**
 * Menjalankan sinkronisasi headless untuk satu modul SRIKANDI milik user.
 */
export async function syncSrikandiModule(params: {
  ownerUserId: number;
  profileId: number;
  profileCode: string;
  moduleSource: string;
  maxPages?: number;
  fetchDetails?: boolean;
  downloadAttachments?: boolean;
}): Promise<{
  runId: number;
  status: "SUCCESS" | "FAILED";
  totalFetched: number;
  newItems: number;
  updatedItems: number;
  errorMessage?: string;
}> {
  const {
    ownerUserId,
    profileId,
    profileCode,
    moduleSource,
    maxPages = 1,
    fetchDetails = true,
    downloadAttachments = false,
  } = params;

  const route = SRIKANDI_MODULE_ROUTES[moduleSource];
  if (!route) {
    throw new Error(`Modul SRIKANDI tidak dikenal: ${moduleSource}`);
  }

  if (!tryAcquireProfileLock(profileId)) {
    throw new Error(
      "Sinkronisasi untuk profil ini sedang berjalan. Tunggu hingga selesai."
    );
  }

  try {
    return await runWithChromiumSlot(() =>
      executeSyncModule({
        ownerUserId,
        profileId,
        profileCode,
        moduleSource,
        route,
        maxPages,
        fetchDetails,
        downloadAttachments,
      })
    );
  } finally {
    releaseProfileLock(profileId);
  }
}

async function notifySessionIssue(
  ownerUserId: number,
  profileId: number,
  profileCode: string,
  reason: string
) {
  try {
    const since = new Date(Date.now() - 24 * 60 * 60 * 1000);
    const recent = await prisma.notifications.findFirst({
      where: {
        user_id: BigInt(ownerUserId),
        entity_type: "srikandi_profiles",
        entity_id: BigInt(profileId),
        read_at: null,
        created_at: { gte: since },
      },
      select: { id: true },
    });
    if (recent) return;

    await prisma.notifications.create({
      data: {
        user_id: BigInt(ownerUserId),
        title: `Sesi SRIKANDI '${profileCode}' Perlu Pembaruan`,
        message: reason,
        entity_type: "srikandi_profiles",
        entity_id: BigInt(profileId),
      },
    });
  } catch {
    // Abaikan kegagalan notifikasi agar tidak mengganggu alur utama
  }
}

async function executeSyncModule(params: {
  ownerUserId: number;
  profileId: number;
  profileCode: string;
  moduleSource: string;
  route: string;
  maxPages: number;
  fetchDetails: boolean;
  downloadAttachments: boolean;
}): Promise<{
  runId: number;
  status: "SUCCESS" | "FAILED";
  totalFetched: number;
  newItems: number;
  updatedItems: number;
  errorMessage?: string;
}> {
  const {
    ownerUserId,
    profileId,
    profileCode,
    moduleSource,
    route,
    maxPages,
    fetchDetails,
    downloadAttachments,
  } = params;

  const run = await prisma.srikandi_sync_runs.create({
    data: {
      owner_user_id: BigInt(ownerUserId),
      profile_id: BigInt(profileId),
      module_source: moduleSource,
      status: "RUNNING",
    },
  });

  const storageState = await loadStorageState(ownerUserId, profileCode);
  if (!storageState) {
    const msg = "Sesi SRIKANDI belum tersedia. Jalankan interactive-seed terlebih dahulu.";
    await prisma.srikandi_sync_runs.update({
      where: { id: run.id },
      data: { status: "FAILED", error_message: msg, finished_at: new Date() },
    });
    return {
      runId: Number(run.id),
      status: "FAILED",
      totalFetched: 0,
      newItems: 0,
      updatedItems: 0,
      errorMessage: msg,
    };
  }

  const browser = await chromium.launch({ headless: true });
  let totalFetched = 0;
  let newItems = 0;
  let updatedItems = 0;

  try {
    const context = await browser.newContext({
      storageState: storageState as never,
      acceptDownloads: true,
      viewport: { width: 1440, height: 900 },
    });
    const page = await context.newPage();

    const interceptedListPayloads: unknown[] = [];
    page.on("response", async (response) => {
      try {
        const url = response.url();
        const ctype = response.headers()["content-type"] || "";
        if (
          ctype.includes("json") &&
          ["/api/", "/surat", "/naskah", "/verifikasi", "/disposisi"].some((k) =>
            url.includes(k)
          )
        ) {
          const json = await response.json();
          if (json && typeof json === "object") {
            interceptedListPayloads.push(json);
          }
        }
      } catch {
        // Abaikan response non-JSON atau stream tertutup
      }
    });

    // 1. Buka /beranda untuk inisialisasi context React SPA
    await page.goto(`${SRIKANDI_BASE_URL}/beranda`, {
      waitUntil: "networkidle",
      timeout: 30000,
    }).catch(() => null);
    await page.waitForTimeout(2000);

    if (
      page.url().includes("/login") ||
      (!page.url().includes("/profile") &&
        (await page.locator('input[type="password"] >> visible=true').count()) > 0)
    ) {
      await prisma.srikandi_profiles.update({
        where: { id: BigInt(profileId) },
        data: { session_status: "EXPIRED", last_checked_at: new Date() },
      });
      const reason =
        "Sesi kedaluwarsa setelah redirect ke halaman login. Perlu Login / Perbarui Sesi.";
      await notifySessionIssue(ownerUserId, profileId, profileCode, reason);
      throw new Error(reason);
    }

    // Tutup modal "Perhatian" / "OK" jika muncul
    const okBtn = page.locator('button:has-text("OK") >> visible=true').first();
    if ((await okBtn.count()) > 0) {
      await okBtn.click().catch(() => null);
      await page.waitForTimeout(800);
    }

    // 2. Navigasi via klik sidebar MUI agar context React SPA tetap terjaga
    let navSuccess = false;
    const clickMenuPair = async (parentText: string, childText: string) => {
      let parentLoc = page
        .locator("div.MuiListItem-root, li.MuiListItem-root")
        .filter({ hasText: parentText })
        .first();
      if (!(await parentLoc.isVisible().catch(() => false))) {
        const menuBtn = page.locator('button:has-text("menu") >> visible=true').first();
        if ((await menuBtn.count()) > 0) {
          await menuBtn.click().catch(() => null);
          await page.waitForTimeout(500);
        }
      }
      await parentLoc.waitFor({ state: "visible", timeout: 12000 });
      const childLoc = page
        .locator(".MuiListItem-root")
        .filter({ hasText: childText })
        .first();
      if (!(await childLoc.isVisible().catch(() => false))) {
        await parentLoc.click();
        await page.waitForTimeout(800);
      }
      await childLoc.waitFor({ state: "visible", timeout: 8000 });
      await childLoc.click();
      navSuccess = true;
    };

    try {
      if (moduleSource === "verifikasi_naskah") {
        await clickMenuPair("Naskah Keluar", "Verifikasi Naskah");
      } else if (moduleSource === "surat_masuk") {
        await clickMenuPair("Naskah Masuk", "Daftar Naskah Masuk");
      } else if (moduleSource === "disposisi") {
        await clickMenuPair("Naskah Masuk", "Disposisi");
      } else if (moduleSource === "surat_keluar") {
        await clickMenuPair("Naskah Keluar", "Daftar Naskah Keluar");
      }
    } catch {
      navSuccess = false;
    }

    if (!navSuccess && !page.url().includes(route)) {
      await page.goto(`${SRIKANDI_BASE_URL}${route}`, {
        waitUntil: "networkidle",
        timeout: 25000,
      }).catch(() => null);
    }

    if (page.url().includes("/profile")) {
      const reason =
        "Portal SRIKANDI mengunci akses di halaman /profile (wajib perbarui kata sandi 3 bulanan). Silakan ganti kata sandi di portal SRIKANDI lalu login ulang.";
      await notifySessionIssue(ownerUserId, profileId, profileCode, reason);
      throw new Error(reason);
    }

    await page
      .waitForSelector('table, .MuiTable-root, .MuiDataGrid-root, [role="grid"]', {
        timeout: 15000,
      })
      .catch(() => null);
    await page.waitForTimeout(2000);

    for (let p = 0; p < maxPages; p++) {
      await page
        .waitForSelector('table tbody tr, .MuiTableBody-root tr, [role="row"]', {
          timeout: 10000,
        })
        .catch(() => null);

      const rows: ScrapedRow[] = await page.evaluate(() => {
        const table = document.querySelector(
          'table, .MuiTable-root, .MuiDataGrid-root, [role="grid"]'
        );
        if (!table) return [];

        const headers = Array.from(
          table.querySelectorAll('th, .MuiTableCell-head, [role="columnheader"]')
        ).map((th) => (th as HTMLElement).innerText?.trim().toLowerCase() ?? "");

        const rowEls = Array.from(
          table.querySelectorAll(
            'tbody tr, .MuiTableBody-root tr, [role="row"]:not([role="columnheader"])'
          )
        );

        const out: Array<{
          nomorNaskah: string;
          tanggalRaw: string;
          pengirim: string;
          penerima: string;
          perihal: string;
          sifatNaskah: string;
          statusSrikandi: string;
          detailUrl: string;
        }> = [];

        for (const tr of rowEls) {
          const cellEls = Array.from(
            tr.querySelectorAll(
              'td, .MuiTableCell-body, [role="cell"], [role="gridcell"]'
            )
          );
          if (cellEls.length === 0) continue;

          const cells = cellEls.map(
            (c) => (c as HTMLElement).innerText?.trim() ?? ""
          );
          const rawText = (tr as HTMLElement).innerText?.trim() ?? "";
          if (
            !rawText ||
            rawText === "Tidak ada data" ||
            rawText === "Gulir ke bawah untuk memuat lebih banyak" ||
            (cells.length <= 2 && rawText.toLowerCase().includes("cari"))
          ) {
            continue;
          }

          let detailUrl = "";
          for (const a of Array.from(tr.querySelectorAll("a[href]"))) {
            const href = (a as HTMLAnchorElement).href || "";
            if (
              href.toLowerCase().includes("/detail") ||
              href.toLowerCase().includes("/view") ||
              !detailUrl
            ) {
              detailUrl = href;
            }
          }

          let nomorNaskah = "";
          let tanggalRaw = "";
          let pengirim = "";
          let penerima = "";
          let perihal = "";
          let sifatNaskah = "";
          let statusSrikandi = "";

          if (headers.length > 0 && cells.length === headers.length) {
            headers.forEach((h, idx) => {
              const val = cells[idx] ?? "";
              if (h.includes("tgl") || h.includes("tanggal")) tanggalRaw = val;
              else if (h.includes("nomor") || h.includes("no naskah"))
                nomorNaskah = val;
              else if (
                h.includes("hal") ||
                h.includes("perihal") ||
                h.includes("ringkasan")
              )
                perihal = val;
              else if (h.includes("asal") || h.includes("pengirim"))
                pengirim = val;
              else if (h.includes("tujuan") || h.includes("penerima"))
                penerima = val;
              else if (h.includes("status")) statusSrikandi = val;
              else if (h.includes("sifat")) sifatNaskah = val;
            });
          } else if (cells.length >= 6) {
            tanggalRaw = cells[1] ?? "";
            nomorNaskah = cells[2] ?? "";
            perihal = cells[3] ?? "";
            pengirim = cells[4] ?? "";
            statusSrikandi = cells[5] ?? "";
          } else {
            nomorNaskah = cells[1] ?? "";
            perihal = cells[2] ?? cells[0] ?? "";
            statusSrikandi = cells[cells.length - 1] ?? "";
          }

          out.push({
            nomorNaskah,
            tanggalRaw,
            pengirim,
            penerima,
            perihal,
            sifatNaskah,
            statusSrikandi,
            detailUrl,
          });
        }
        return out;
      });

      for (const row of rows) {
        if (isUiFilterArtifact(row)) continue;
        totalFetched++;

        const externalKey = computeExternalKey({
          detailUrl: row.detailUrl,
          moduleSource,
          nomorNaskah: row.nomorNaskah,
          tanggalRaw: row.tanggalRaw,
          perihal: row.perihal || "(Tanpa Perihal)",
        });

        const existing = await prisma.srikandi_documents.findUnique({
          where: {
            owner_user_id_profile_id_external_key: {
              owner_user_id: BigInt(ownerUserId),
              profile_id: BigInt(profileId),
              external_key: externalKey,
            },
          },
          select: { id: true },
        });

        const doc = await prisma.srikandi_documents.upsert({
          where: {
            owner_user_id_profile_id_external_key: {
              owner_user_id: BigInt(ownerUserId),
              profile_id: BigInt(profileId),
              external_key: externalKey,
            },
          },
          create: {
            owner_user_id: BigInt(ownerUserId),
            profile_id: BigInt(profileId),
            external_key: externalKey,
            module_source: moduleSource,
            nomor_naskah: row.nomorNaskah || "-",
            tanggal_naskah_raw: row.tanggalRaw || null,
            pengirim: row.pengirim || null,
            penerima: row.penerima || null,
            perihal: (row.perihal || "(Tanpa Perihal)").slice(0, 500),
            sifat_naskah: row.sifatNaskah || null,
            status_srikandi: row.statusSrikandi || null,
            detail_url: row.detailUrl || null,
          },
          update: {
            nomor_naskah: row.nomorNaskah || "-",
            tanggal_naskah_raw: row.tanggalRaw || null,
            pengirim: row.pengirim || null,
            penerima: row.penerima || null,
            perihal: (row.perihal || "(Tanpa Perihal)").slice(0, 500),
            sifat_naskah: row.sifatNaskah || null,
            status_srikandi: row.statusSrikandi || null,
            detail_url: row.detailUrl || null,
            updated_at: new Date(),
          },
        });

        if (existing) updatedItems++;
        else newItems++;

        if ((fetchDetails || downloadAttachments) && row.detailUrl) {
          await scrapeDetailAndAttachments({
            context,
            ownerUserId,
            profileCode,
            documentId: Number(doc.id),
            detailUrl: row.detailUrl,
            fetchDetails,
            downloadAttachments,
          });
        }
      }

      if (p + 1 < maxPages) {
        const nextBtn = page.locator(
          'button[aria-label*="next" i], button:has-text("Next"), li.next a'
        );
        if ((await nextBtn.count()) > 0 && (await nextBtn.first().isEnabled())) {
          await nextBtn.first().click();
          await page.waitForTimeout(2000);
        } else {
          break;
        }
      }
    }

    await prisma.srikandi_profiles.update({
      where: { id: BigInt(profileId) },
      data: {
        session_status: "VALID",
        last_checked_at: new Date(),
        last_sync_at: new Date(),
      },
    });

    await prisma.srikandi_sync_runs.update({
      where: { id: run.id },
      data: {
        status: "SUCCESS",
        total_fetched: totalFetched,
        new_items: newItems,
        updated_items: updatedItems,
        finished_at: new Date(),
      },
    });

    return {
      runId: Number(run.id),
      status: "SUCCESS",
      totalFetched,
      newItems,
      updatedItems,
    };
  } catch (err) {
    const msg = err instanceof Error ? err.message : String(err);
    await prisma.srikandi_sync_runs.update({
      where: { id: run.id },
      data: {
        status: "FAILED",
        total_fetched: totalFetched,
        new_items: newItems,
        updated_items: updatedItems,
        error_message: msg,
        finished_at: new Date(),
      },
    });
    return {
      runId: Number(run.id),
      status: "FAILED",
      totalFetched,
      newItems,
      updatedItems,
      errorMessage: msg,
    };
  } finally {
    await browser.close();
  }
}

async function scrapeDetailAndAttachments(params: {
  context: BrowserContext;
  ownerUserId: number;
  profileCode: string;
  documentId: number;
  detailUrl: string;
  fetchDetails: boolean;
  downloadAttachments: boolean;
}) {
  const {
    context,
    ownerUserId,
    profileCode,
    documentId,
    detailUrl,
    fetchDetails,
    downloadAttachments,
  } = params;

  const detailPage = await context.newPage();
  const interceptedApiPayloads: unknown[] = [];

  detailPage.on("response", async (response) => {
    try {
      const url = response.url();
      const ctype = response.headers()["content-type"] || "";
      if (
        ctype.includes("json") &&
        ["/api/", "/naskah", "/verifikasi", "/detail"].some((k) =>
          url.includes(k)
        )
      ) {
        const json = await response.json();
        if (json && typeof json === "object") {
          interceptedApiPayloads.push(json);
        }
      }
    } catch {
      // Abaikan response gagal parse
    }
  });

  try {
    await detailPage.goto(detailUrl, {
      waitUntil: "domcontentloaded",
      timeout: 30000,
    });
    await detailPage.waitForTimeout(2500);

    if (fetchDetails) {
      // Expand accordion detail (Verifikator, Penandatangan, Linimasa, Riwayat, Lampiran)
      const accKeywords = [
        "Daftar Verifikator",
        "Daftar Penandatangan",
        "Linimasa",
        "Daftar Riwayat",
        "Lampiran",
      ];
      for (const kw of accKeywords) {
        const acc = detailPage
          .locator(`div:has-text("${kw}") >> visible=true`)
          .last();
        if ((await acc.count()) > 0) {
          await acc.click({ timeout: 1000 }).catch(() => null);
          await detailPage.waitForTimeout(400);
        }
      }

      const domDetail = await detailPage.evaluate(() => {
        const fields: Record<string, string> = {};
        const verifikatorList: string[][] = [];
        const penandatanganList: string[][] = [];
        const historyLogs: string[] = [];

        const labels = Array.from(
          document.querySelectorAll(
            "label, .MuiFormLabel-root, dt, th, strong, .font-medium"
          )
        );
        for (const lbl of labels) {
          const key = (lbl as HTMLElement).innerText?.trim().replace(/:$/, "");
          if (!key || key.length > 50) continue;
          const container = lbl.closest(
            ".MuiFormControl-root, .row, .form-group, tr, div"
          );
          if (!container) continue;
          const valEl = container.querySelector(
            "input, textarea, select, .MuiTypography-root:not(.MuiFormLabel-root), dd, td, p"
          ) as HTMLInputElement | HTMLElement | null;
          if (valEl && valEl !== lbl) {
            const val =
              ("value" in valEl ? valEl.value : valEl.innerText) ?? "";
            if (val.trim()) fields[key] = val.trim();
          }
        }

        const tables = Array.from(
          document.querySelectorAll("table, .MuiTable-root")
        );
        for (const tbl of tables) {
          const tblText = (tbl as HTMLElement).innerText || "";
          const rows = Array.from(tbl.querySelectorAll("tbody tr, tr"));
          if (
            tblText.includes("Verifikator") ||
            tblText.includes("Paraf") ||
            tblText.includes("URUTAN")
          ) {
            for (const tr of rows) {
              const cells = Array.from(tr.querySelectorAll("td, th")).map(
                (c) => (c as HTMLElement).innerText?.trim() ?? ""
              );
              if (cells.length >= 2) verifikatorList.push(cells);
            }
          } else if (
            tblText.includes("Penandatangan") ||
            tblText.includes("TTE")
          ) {
            for (const tr of rows) {
              const cells = Array.from(tr.querySelectorAll("td, th")).map(
                (c) => (c as HTMLElement).innerText?.trim() ?? ""
              );
              if (cells.length >= 2) penandatanganList.push(cells);
            }
          }
        }

        const logEls = document.querySelectorAll(
          '.timeline-item, .history-log, .log-item, .activity-item, [class*="timeline" i]'
        );
        for (const el of Array.from(logEls)) {
          const txt = (el as HTMLElement).innerText?.trim();
          if (txt) historyLogs.push(txt);
        }

        return { fields, verifikatorList, penandatanganList, historyLogs };
      });

      const s3Urls = extractS3UrlsFromApiPayloads(interceptedApiPayloads);
      const isiRingkas = pickIsiRingkas(domDetail.fields);

      await prisma.srikandi_documents.update({
        where: { id: BigInt(documentId) },
        data: {
          ...(isiRingkas ? { isi_ringkas: isiRingkas } : {}),
          ...(domDetail.verifikatorList.length > 0
            ? { verifikator_json: domDetail.verifikatorList }
            : {}),
          ...(domDetail.penandatanganList.length > 0
            ? { penandatangan_json: domDetail.penandatanganList }
            : {}),
          ...(domDetail.historyLogs.length > 0
            ? { linimasa_json: domDetail.historyLogs }
            : {}),
          detail_metadata: {
            fields: domDetail.fields,
            s3Urls,
          },
          updated_at: new Date(),
        },
      });
    }

    if (downloadAttachments) {
      const downloadLinks = detailPage.locator(
        'a[href*=".pdf" i], button:has-text("Unduh"), a:has-text("Unduh")'
      );
      const count = Math.min(await downloadLinks.count(), 3);
      if (count > 0) {
        const dir = getSrikandiUserFilesDir(ownerUserId, profileCode);
        await fs.mkdir(dir, { recursive: true });

        for (let i = 0; i < count; i++) {
          const [download] = await Promise.all([
            detailPage
              .waitForEvent("download", { timeout: 10000 })
              .catch(() => null),
            downloadLinks.nth(i).click().catch(() => null),
          ]);
          if (!download) continue;

          const suggested =
            download.suggestedFilename() || `lampiran_${i + 1}.pdf`;
          const safeName = suggested.replace(/[^A-Za-z0-9._-]/g, "_");
          const targetPath = path.join(dir, `doc_${documentId}_${safeName}`);
          await download.saveAs(targetPath);

          const buf = await fs.readFile(targetPath);
          const validPdf = isValidSrikandiPdf(buf);
          const hash = sha256Hex(buf);
          const relPath = path
            .relative(process.cwd(), targetPath)
            .replace(/\\/g, "/");

          await prisma.srikandi_attachments.create({
            data: {
              owner_user_id: BigInt(ownerUserId),
              document_id: BigInt(documentId),
              filename: safeName,
              file_type: "pdf",
              size_bytes: BigInt(buf.length),
              sha256: hash,
              storage_path: relPath,
              is_valid_pdf: validPdf,
            },
          });

          if (validPdf) {
            const pdfText = await extractPdfTextFromFile(targetPath);
            if (pdfText) {
              await prisma.srikandi_documents.update({
                where: { id: BigInt(documentId) },
                data: { raw_text: pdfText, updated_at: new Date() },
              });
            }
          }
        }
      }
    }
  } finally {
    await detailPage.close();
  }
}
