"use client";

import React from "react";

export default function PrintTriggerButton() {
  return (
    <button
      type="button"
      onClick={() => window.print()}
      className="px-4 py-2 bg-blue-700 hover:bg-blue-800 text-white rounded-lg text-sm font-medium"
    >
      Cetak / Simpan PDF
    </button>
  );
}
