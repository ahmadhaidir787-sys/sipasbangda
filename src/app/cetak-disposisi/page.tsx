import { requirePageSession } from "@/lib/rbac";
import { prisma } from "@/lib/prisma";
import PrintTriggerButton from "./PrintTriggerButton";

export default async function CetakDisposisiPage({
  searchParams,
}: {
  searchParams: Promise<{ type?: string; id?: string }>;
}) {
  await requirePageSession();
  const params = await searchParams;
  const type = (params.type ?? "DIRJEN").toUpperCase();
  const id = Number(params.id ?? 0);

  if (!Number.isInteger(id) || id < 1) {
    return <div className="p-8 text-sm">ID disposisi tidak valid.</div>;
  }

  if (type === "INTERNAL") {
    const sk = await prisma.surat_keluar.findUnique({
      where: { id: BigInt(id) },
      include: { units_surat_keluar_unit_pengolah_idTounits: true },
    });
    if (!sk) return <div className="p-8 text-sm">Surat internal tidak ditemukan.</div>;

    return (
      <div className="min-h-screen bg-white p-8 max-w-3xl mx-auto text-slate-900">
        <div className="no-print mb-6 flex justify-between items-center">
          <span className="text-xs text-slate-500">Pratinjau Cetak Lembar Disposisi Internal</span>
          <PrintTriggerButton />
        </div>
        <div className="border-2 border-black p-6 space-y-4">
          <div className="text-center border-b-2 border-black pb-3">
            <div className="font-bold text-sm uppercase">
              Kementerian Dalam Negeri Republik Indonesia
            </div>
            <div className="font-bold text-base uppercase">
              Direktorat Jenderal Bina Pembangunan Daerah
            </div>
            <div className="text-xs mt-1">
              LEMBAR DISPOSISI SURAT INTERNAL ({sk.units_surat_keluar_unit_pengolah_idTounits.unit_name})
            </div>
          </div>
          <div className="grid grid-cols-2 gap-3 text-xs">
            <div>No. Disposisi: <b>{sk.nomor_disposisi ?? "-"}</b></div>
            <div>No. Agenda: <b>{sk.nomor_agenda}</b></div>
            <div>No. Nota Dinas: <b>{sk.nomor_nota_dinas ?? "-"}</b></div>
            <div>Sifat: <b>{sk.sifat_surat}</b></div>
            <div className="col-span-2">Tujuan: <b>{sk.tujuan_nama}</b></div>
            <div className="col-span-2">Perihal: <b>{sk.perihal}</b></div>
          </div>
          <div className="border-t border-black pt-3 min-h-36 text-xs">
            <div className="font-bold mb-1">Keterangan / Arahan:</div>
            <p className="whitespace-pre-wrap">{sk.keterangan ?? "-"}</p>
          </div>
        </div>
      </div>
    );
  }

  const disp = await prisma.disposisi.findUnique({
    where: { id: BigInt(id) },
    include: {
      surat_masuk: true,
      disposisi_tujuan: { include: { units: true } },
    },
  });
  if (!disp) {
    return <div className="p-8 text-sm">Data disposisi tidak ditemukan.</div>;
  }

  const titleMap: Record<string, string> = {
    DIRJEN: "LEMBAR DISPOSISI DIREKTUR JENDERAL BINA PEMBANGUNAN DAERAH",
    SESDITJEN: "LEMBAR DISPOSISI SEKRETARIS DIREKTORAT JENDERAL",
    TUPIM: "LEMBAR DISPOSISI KASUBBAG TU PIMPINAN",
  };

  return (
    <div className="min-h-screen bg-white p-8 max-w-3xl mx-auto text-slate-900">
      <div className="no-print mb-6 flex justify-between items-center">
        <span className="text-xs text-slate-500">Pratinjau Cetak ({type})</span>
        <PrintTriggerButton />
      </div>

      <div className="border-2 border-black p-6 space-y-4">
        <div className="text-center border-b-2 border-black pb-3">
          <div className="font-bold text-sm uppercase">
            Kementerian Dalam Negeri Republik Indonesia
          </div>
          <div className="font-bold text-base uppercase">
            {titleMap[type] ?? titleMap.DIRJEN}
          </div>
        </div>

        <div className="grid grid-cols-2 gap-3 text-xs">
          <div>
            No. Agenda Dirjen: <b>{disp.surat_masuk.nomor_agenda}</b>
          </div>
          <div>
            No. Agenda Sesditjen: <b>{disp.nomor_agenda_sesditjen ?? disp.surat_masuk.nomor_agenda_sesditjen ?? "-"}</b>
          </div>
          <div>
            Surat Dari: <b>{disp.surat_masuk.asal_nama}</b>
          </div>
          <div>
            No. &amp; Tgl Surat: <b>{disp.surat_masuk.nomor_surat}</b> (
            {disp.surat_masuk.tanggal_surat.toISOString().slice(0, 10)})
          </div>
          <div className="col-span-2">
            Perihal: <b>{disp.surat_masuk.perihal}</b>
          </div>
        </div>

        <div className="grid grid-cols-2 border-t border-black pt-3 gap-4 text-xs min-h-40">
          <div className="border-r border-black pr-3">
            <div className="font-bold mb-1">Diteruskan Kepada Yth.:</div>
            <ul className="list-disc pl-4 space-y-1">
              {disp.disposisi_tujuan.map((t) => (
                <li key={t.id.toString()}>{t.units.unit_name}</li>
              ))}
            </ul>
          </div>
          <div>
            <div className="font-bold mb-1">
              Isi Disposisi ({disp.nama_pemberi_arahan}):
            </div>
            <p className="whitespace-pre-wrap">{disp.instruksi}</p>
          </div>
        </div>
      </div>
    </div>
  );
}
