import crypto from "crypto";
import fs from "fs/promises";
import path from "path";
import { chromium, type Browser, type BrowserContext, type Page } from "playwright";
import { prisma } from "@/lib/prisma";
import { encryptSessionJson } from "./crypto";
import { SRIKANDI_BASE_URL } from "./scraper";
import { getSrikandiSessionPath } from "./storage";

interface PendingLoginSession {
  loginSessionId: string;
  ownerUserId: number;
  profileId: number;
  profileCode: string;
  browser: Browser;
  context: BrowserContext;
  page: Page;
  stage: "CREDENTIALS" | "OTP";
  timer: ReturnType<typeof setTimeout>;
}

const LOGIN_TTL_MS = 5 * 60 * 1000; // 5 menit
const pendingLogins = new Map<string, PendingLoginSession>();

async function cleanupPendingLogin(loginSessionId: string) {
  const sess = pendingLogins.get(loginSessionId);
  if (!sess) return;
  clearTimeout(sess.timer);
  pendingLogins.delete(loginSessionId);
  await sess.browser.close().catch(() => null);
}

async function saveEncryptedState(
  ownerUserId: number,
  profileCode: string,
  context: BrowserContext
) {
  const state = await context.storageState();
  const sessionPath = getSrikandiSessionPath(ownerUserId, profileCode);
  await fs.mkdir(path.dirname(sessionPath), { recursive: true });
  const encrypted = encryptSessionJson(JSON.stringify(state));
  await fs.writeFile(sessionPath, encrypted, { mode: 0o600 });
}

async function extractCaptchaDataUrl(page: Page): Promise<string | null> {
  const captchaInput = page
    .locator('input[placeholder*="Captcha" i] >> visible=true')
    .first();
  if ((await captchaInput.count()) === 0) return null;

  return page.evaluate(() => {
    const canvases = Array.from(document.querySelectorAll("canvas"));
    const canvas =
      canvases.find((c) => c.offsetParent !== null) || canvases[0];
    if (canvas) {
      try {
        return canvas.toDataURL("image/png");
      } catch {
        return null;
      }
    }
    const imgs = Array.from(document.querySelectorAll("img"));
    const captchaImg = imgs.find(
      (img) =>
        img.offsetParent !== null &&
        (img.alt?.toLowerCase().includes("captcha") ||
          img.src?.toLowerCase().includes("captcha"))
    );
    return captchaImg?.src || null;
  });
}

/**
 * Langkah 1: Membuka halaman login SRIKANDI secara headless dan memeriksa apakah ada CAPTCHA.
 */
export async function startUiSrikandiLogin(params: {
  ownerUserId: number;
  profileId: number;
  profileCode: string;
}): Promise<{
  loginSessionId: string;
  hasCaptcha: boolean;
  captchaDataUrl: string | null;
}> {
  const browser = await chromium.launch({ headless: true });
  try {
    const context = await browser.newContext();
    const page = await context.newPage();
    await page.goto(`${SRIKANDI_BASE_URL}/login`, {
      waitUntil: "domcontentloaded",
      timeout: 30000,
    });
    await page
      .waitForSelector('input[name="username"], input[type="text"]', {
        state: "visible",
        timeout: 12000,
      })
      .catch(() => null);
    await page.waitForTimeout(1000);

    const captchaDataUrl = await extractCaptchaDataUrl(page);
    const loginSessionId = crypto.randomUUID();
    const timer = setTimeout(() => {
      void cleanupPendingLogin(loginSessionId);
    }, LOGIN_TTL_MS);

    pendingLogins.set(loginSessionId, {
      loginSessionId,
      ownerUserId: params.ownerUserId,
      profileId: params.profileId,
      profileCode: params.profileCode,
      browser,
      context,
      page,
      stage: "CREDENTIALS",
      timer,
    });

    return {
      loginSessionId,
      hasCaptcha: Boolean(captchaDataUrl),
      captchaDataUrl,
    };
  } catch (err) {
    await browser.close().catch(() => null);
    throw err;
  }
}

/**
 * Langkah 2: Mengisi kredensial (dan CAPTCHA yang diketik user) lalu mendeteksi OTP atau sukses.
 */
export async function submitUiSrikandiCredentials(params: {
  loginSessionId: string;
  ownerUserId: number;
  username: string;
  password: string;
  captchaText?: string;
}): Promise<{
  status: "SUCCESS" | "OTP_REQUIRED" | "RETRY";
  message: string;
  captchaDataUrl?: string | null;
}> {
  const sess = pendingLogins.get(params.loginSessionId);
  if (!sess || sess.ownerUserId !== params.ownerUserId) {
    throw new Error("Sesi login tidak ditemukan atau sudah kedaluwarsa.");
  }

  const { page, context, ownerUserId, profileId, profileCode } = sess;

  const userSelectors = [
    'input[name="username"] >> visible=true',
    'input[placeholder*="Nama Pengguna" i] >> visible=true',
    'input[name="email"] >> visible=true',
    'input[type="text"] >> visible=true',
  ];
  for (const sel of userSelectors) {
    const loc = page.locator(sel).first();
    if ((await loc.count()) > 0) {
      await loc.fill(params.username);
      break;
    }
  }

  const passSelectors = [
    'input[name="password"] >> visible=true',
    'input[placeholder*="Kata Sandi" i] >> visible=true',
    'input[type="password"] >> visible=true',
  ];
  for (const sel of passSelectors) {
    const loc = page.locator(sel).first();
    if ((await loc.count()) > 0) {
      await loc.fill(params.password);
      break;
    }
  }

  if (params.captchaText) {
    const capLoc = page
      .locator('input[placeholder*="Captcha" i] >> visible=true')
      .first();
    if ((await capLoc.count()) > 0) {
      await capLoc.fill(params.captchaText.trim());
    }
  }

  const submitSelectors = [
    'button[type="submit"] >> visible=true',
    'button:has-text("Masuk") >> visible=true',
    'button:has-text("Login") >> visible=true',
    ".MuiButton-containedPrimary >> visible=true",
  ];
  let clicked = false;
  for (const sel of submitSelectors) {
    const btn = page.locator(sel).first();
    if ((await btn.count()) > 0) {
      await btn.click();
      clicked = true;
      break;
    }
  }
  if (!clicked) {
    await page.keyboard.press("Enter");
  }

  await page.waitForTimeout(3500);
  await page.waitForLoadState("domcontentloaded").catch(() => null);

  const otpLoc = page
    .locator('input[placeholder*="Kode OTP" i], input[name="code"] >> visible=true')
    .first();
  if ((await otpLoc.count()) > 0 && (await otpLoc.isVisible().catch(() => false))) {
    sess.stage = "OTP";
    return {
      status: "OTP_REQUIRED",
      message: "Masukkan kode OTP dari akun SRIKANDI Anda.",
    };
  }

  const stillOnLogin =
    page.url().includes("/login") ||
    (await page.locator('input[type="password"] >> visible=true').count()) > 0;

  if (stillOnLogin) {
    const newCaptcha = await extractCaptchaDataUrl(page);
    return {
      status: "RETRY",
      message: "Login gagal. Periksa kembali username, kata sandi, atau kode CAPTCHA.",
      captchaDataUrl: newCaptcha,
    };
  }

  await saveEncryptedState(ownerUserId, profileCode, context);
  await prisma.srikandi_profiles.update({
    where: { id: BigInt(profileId) },
    data: { session_status: "VALID", last_checked_at: new Date() },
  });
  await cleanupPendingLogin(params.loginSessionId);

  return {
    status: "SUCCESS",
    message: "Login berhasil dan sesi SRIKANDI telah disimpan.",
  };
}

/**
 * Langkah 3: Mengirimkan kode OTP untuk menyelesaikan login 2FA SRIKANDI.
 */
export async function submitUiSrikandiOtp(params: {
  loginSessionId: string;
  ownerUserId: number;
  otpCode: string;
  rememberDevice?: boolean;
}): Promise<{
  status: "SUCCESS" | "OTP_INVALID";
  message: string;
}> {
  const sess = pendingLogins.get(params.loginSessionId);
  if (
    !sess ||
    sess.ownerUserId !== params.ownerUserId ||
    sess.stage !== "OTP"
  ) {
    throw new Error("Sesi OTP tidak ditemukan atau sudah kedaluwarsa.");
  }

  const { page, context, ownerUserId, profileId, profileCode } = sess;
  const otpLoc = page
    .locator('input[placeholder*="Kode OTP" i], input[name="code"] >> visible=true')
    .first();

  await otpLoc.click();
  await otpLoc.fill("");
  await otpLoc.pressSequentially(params.otpCode.trim(), { delay: 30 });

  if (params.rememberDevice) {
    const cb = page.locator('input[type="checkbox"] >> visible=true').first();
    if ((await cb.count()) > 0) {
      await cb.check().catch(() => null);
    }
  }

  const lanjutBtn = page
    .locator('button:has-text("LANJUTKAN") >> visible=true, button[type="submit"] >> visible=true')
    .first();
  if ((await lanjutBtn.count()) > 0) {
    await lanjutBtn.click();
  } else {
    await page.keyboard.press("Enter");
  }

  await page.waitForTimeout(4000);
  await page.waitForLoadState("domcontentloaded").catch(() => null);

  const stillOtpOrLogin =
    page.url().includes("/login") ||
    (await otpLoc.isVisible().catch(() => false));

  if (stillOtpOrLogin) {
    return {
      status: "OTP_INVALID",
      message: "Kode OTP tidak valid atau sudah kedaluwarsa. Silakan coba lagi.",
    };
  }

  await saveEncryptedState(ownerUserId, profileCode, context);
  await prisma.srikandi_profiles.update({
    where: { id: BigInt(profileId) },
    data: { session_status: "VALID", last_checked_at: new Date() },
  });
  await cleanupPendingLogin(params.loginSessionId);

  return {
    status: "SUCCESS",
    message: "Verifikasi OTP berhasil dan sesi SRIKANDI telah disimpan.",
  };
}

export async function cancelUiSrikandiLogin(
  loginSessionId: string,
  ownerUserId: number
): Promise<void> {
  const sess = pendingLogins.get(loginSessionId);
  if (sess && sess.ownerUserId === ownerUserId) {
    await cleanupPendingLogin(loginSessionId);
  }
}
