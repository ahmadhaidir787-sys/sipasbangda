const activeProfileLocks = new Set<number>();
let activeBrowsers = 0;
const waitQueue: Array<() => void> = [];

export function getMaxConcurrentBrowsers(): number {
  const envVal = Number(process.env.SRIKANDI_MAX_CONCURRENT_BROWSERS || "2");
  return Number.isFinite(envVal) && envVal >= 1 ? Math.floor(envVal) : 2;
}

export function isProfileSyncing(profileId: number): boolean {
  return activeProfileLocks.has(profileId);
}

export function tryAcquireProfileLock(profileId: number): boolean {
  if (activeProfileLocks.has(profileId)) return false;
  activeProfileLocks.add(profileId);
  return true;
}

export function releaseProfileLock(profileId: number): void {
  activeProfileLocks.delete(profileId);
}

/**
 * Membatasi jumlah proses Chromium headless yang berjalan bersamaan di server.
 */
export async function runWithChromiumSlot<T>(fn: () => Promise<T>): Promise<T> {
  const maxConcurrent = getMaxConcurrentBrowsers();
  if (activeBrowsers >= maxConcurrent) {
    await new Promise<void>((resolve) => {
      waitQueue.push(resolve);
    });
  }
  activeBrowsers++;
  try {
    return await fn();
  } finally {
    activeBrowsers--;
    const next = waitQueue.shift();
    if (next) next();
  }
}

export function getSyncQueueStatus() {
  return {
    activeProfileIds: Array.from(activeProfileLocks),
    activeBrowsers,
    queuedCount: waitQueue.length,
    maxConcurrentBrowsers: getMaxConcurrentBrowsers(),
  };
}
