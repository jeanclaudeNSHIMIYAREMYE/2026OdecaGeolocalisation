import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router } from '@inertiajs/react';

const STYLES_PAGE = `
@keyframes suiviMenagesEntree {
    from { opacity: 0; transform: translateY(14px); }
    to { opacity: 1; transform: translateY(0); }
}
@keyframes suiviMenagesHalo {
    0%, 100% { transform: translate(0, 0) scale(1); opacity: .35; }
    50% { transform: translate(-16px, 12px) scale(1.12); opacity: .65; }
}
.suivi-menages-entree {
    opacity: 0;
    animation: suiviMenagesEntree .55s cubic-bezier(.22, 1, .36, 1) forwards;
}
.suivi-menages-halo {
    animation: suiviMenagesHalo 9s ease-in-out infinite;
}
.suivi-menages-ligne {
    opacity: 0;
    animation: suiviMenagesEntree .45s cubic-bezier(.22, 1, .36, 1) forwards;
}
.suivi-menages-ligne:hover {
    box-shadow: inset 3px 0 0 #2F7D4F;
}
.suivi-menages-action {
    transition: transform .2s ease, box-shadow .2s ease, background-color .2s ease;
}
.suivi-menages-action:hover {
    transform: translateY(-2px);
    box-shadow: 0 8px 18px rgba(59, 34, 24, .14);
}
@media (prefers-reduced-motion: reduce) {
    .suivi-menages-entree, .suivi-menages-halo, .suivi-menages-ligne {
        animation: none !important;
        opacity: 1 !important;
    }
    .suivi-menages-action { transition: none !important; }
}
`;

export default function Menages({ menages }) {
    const parcellesAConfirmer = menages.data.reduce(
        (total, menage) => total + Number(menage.parcelles_sans_enqueteur ?? 0),
        0,
    );
    const reponsesAConfirmer = menages.data.reduce(
        (total, menage) => total + Number(menage.reponses_sans_enqueteur ?? 0),
        0,
    );

    const changerPage = (page) => {
        router.get(
            route('suivi-enqueteurs.index'),
            { page },
            { preserveScroll: true },
        );
    };

    return (
        <AuthenticatedLayout
            header={
                <h2 className="text-xl font-semibold leading-tight text-gray-800">
                    Suivi des données terrain
                </h2>
            }
        >
            <Head title="Ménages à confirmer" />
            <style>{STYLES_PAGE}</style>

            <main className="min-h-full bg-gradient-to-b from-[#FAF4EA] via-[#FCFAF6] to-white py-8 sm:py-10">
                <div className="mx-auto max-w-7xl space-y-6 px-4 sm:px-6 lg:px-8">
                    <section
                        className="suivi-menages-entree relative isolate overflow-hidden rounded-3xl bg-gradient-to-br from-[#5A2E1E] via-[#3B2218] to-[#26150E] px-6 py-7 text-white shadow-xl sm:px-9 sm:py-9"
                    >
                        <div className="suivi-menages-halo absolute -right-12 -top-20 -z-10 h-72 w-72 rounded-full bg-[#D9A441]/40 blur-3xl" />
                        <div className="absolute inset-x-0 top-0 h-1 bg-gradient-to-r from-[#B8322A] via-[#D9A441] to-[#2F7D4F]" />
                        <div className="flex flex-wrap items-end justify-between gap-6">
                            <div className="max-w-3xl">
                                <p className="text-xs font-bold uppercase tracking-[0.2em] text-[#F0D39B]">
                                    Tableau de supervision
                                </p>
                                <h1 className="mt-3 text-2xl font-bold tracking-tight sm:text-3xl">
                                    Ménages à confirmer
                                </h1>
                                <p className="mt-2 max-w-2xl text-sm leading-6 text-white/75 sm:text-base">
                                    Attribuez chaque parcelle et les réponses au questionnaire à l’enquêteur qui les a réalisées.
                                </p>
                            </div>
                            <div className="rounded-2xl border border-white/15 bg-white/10 px-5 py-3 backdrop-blur-sm">
                                <p className="text-xs font-medium text-white/70">Ménages concernés</p>
                                <p className="mt-1 text-2xl font-bold">{menages.total}</p>
                            </div>
                        </div>
                    </section>

                    <section className="grid gap-4 sm:grid-cols-2">
                        {[
                            ['Parcelles à confirmer', parcellesAConfirmer, 'text-[#9A5A11]', 'bg-[#FFF4DD]'],
                            ['Réponses à confirmer', reponsesAConfirmer, 'text-[#9F3129]', 'bg-[#FFF0EC]'],
                        ].map(([label, valeur, texte, fond], index) => (
                            <article
                                key={label}
                                className="suivi-menages-entree rounded-2xl border border-[#E8D9C3]/80 bg-white p-5 shadow-sm transition hover:-translate-y-0.5 hover:shadow-md"
                                style={{ animationDelay: `${100 + index * 90}ms` }}
                            >
                                <div className="flex items-center justify-between gap-4">
                                    <div>
                                        <p className="text-sm font-medium text-gray-500">{label}</p>
                                        <p className={`mt-2 text-3xl font-bold ${texte}`}>{valeur}</p>
                                    </div>
                                    <span className={`grid h-12 w-12 place-items-center rounded-2xl ${fond}`}>
                                        <span className={`text-xl font-bold ${texte}`}>{index === 0 ? 'P' : 'R'}</span>
                                    </span>
                                </div>
                                <p className="mt-2 text-xs text-gray-400">
                                    Données des ménages affichés sur cette page
                                </p>
                            </article>
                        ))}
                    </section>

                    <section
                        className="suivi-menages-entree overflow-hidden rounded-2xl border border-[#E8D9C3]/80 bg-white shadow-sm"
                        style={{ animationDelay: '260ms' }}
                    >
                        <div className="flex flex-wrap items-center justify-between gap-3 border-b border-[#EFE3D0] bg-[#FFFBF5] px-5 py-4 sm:px-6">
                            <div>
                                <h2 className="font-semibold text-[#3B2218]">Liste des ménages</h2>
                                <p className="mt-1 text-xs text-gray-500">
                                    Un ménage n’est affiché qu’une seule fois, même s’il est associé à plusieurs collines.
                                </p>
                            </div>
                            <span className="rounded-full bg-[#F3E8D5] px-3 py-1 text-xs font-semibold text-[#6A4630]">
                                {menages.total} résultat(s)
                            </span>
                        </div>

                        <div className="overflow-x-auto">
                            <table className="min-w-[780px] w-full divide-y divide-[#EFE3D0] text-left text-sm">
                                <thead className="bg-[#FAF4EA] text-[11px] uppercase tracking-[0.12em] text-[#806B58]">
                                    <tr>
                                        <th className="px-5 py-3.5">Ménage</th>
                                        <th className="px-5 py-3.5">Colline(s) associée(s)</th>
                                        <th className="px-5 py-3.5">Parcelles</th>
                                        <th className="px-5 py-3.5">Réponses</th>
                                        <th className="px-5 py-3.5 text-right">Action</th>
                                    </tr>
                                </thead>
                                <tbody className="divide-y divide-[#F3EADF]">
                                    {menages.data.length === 0 ? (
                                        <tr>
                                            <td colSpan="5" className="px-6 py-16 text-center">
                                                <div className="mx-auto grid h-14 w-14 place-items-center rounded-2xl bg-green-50 text-2xl text-green-700">
                                                    ✓
                                                </div>
                                                <p className="mt-4 font-semibold text-[#3B2218]">
                                                    Tout est à jour
                                                </p>
                                                <p className="mt-1 text-sm text-gray-500">
                                                    Aucun ménage ne contient de parcelle ou réponse sans enquêteur.
                                                </p>
                                            </td>
                                        </tr>
                                    ) : (
                                        menages.data.map((menage, index) => {
                                            const collines = [
                                                ...(menage.colline ? [menage.colline] : []),
                                                ...(menage.collines ?? []),
                                            ].filter(
                                                (colline, collineIndex, liste) =>
                                                    liste.findIndex((element) => element.id === colline.id) === collineIndex,
                                            );

                                            return (
                                                <tr
                                                    key={menage.id}
                                                    className="suivi-menages-ligne transition-colors hover:bg-[#FFFCF6]"
                                                    style={{ animationDelay: `${Math.min(index * 45, 450)}ms` }}
                                                >
                                                    <td className="px-5 py-4">
                                                        <p className="font-semibold text-[#3B2218]">
                                                            {menage.code_menage ?? `Ménage #${menage.id}`}
                                                        </p>
                                                        <p className="mt-1 text-xs text-gray-500">
                                                            {menage.prenom_chef_menage} {menage.nom_chef_menage}
                                                        </p>
                                                    </td>
                                                    <td className="px-5 py-4">
                                                        <div className="flex flex-wrap gap-1.5">
                                                            {collines.length > 0 ? collines.map((colline) => (
                                                                <span
                                                                    key={colline.id}
                                                                    className="rounded-full border border-[#E8D9C3] bg-[#FFFBF5] px-2.5 py-1 text-xs text-[#6A5947]"
                                                                >
                                                                    {colline.nom}
                                                                </span>
                                                            )) : <span className="text-gray-400">—</span>}
                                                        </div>
                                                    </td>
                                                    <td className="px-5 py-4">
                                                        <span className="inline-flex min-w-9 justify-center rounded-full bg-[#FFF4DD] px-2.5 py-1 text-xs font-bold text-[#9A5A11]">
                                                            {menage.parcelles_sans_enqueteur}
                                                        </span>
                                                    </td>
                                                    <td className="px-5 py-4">
                                                        <span className="inline-flex min-w-9 justify-center rounded-full bg-[#FFF0EC] px-2.5 py-1 text-xs font-bold text-[#9F3129]">
                                                            {menage.reponses_sans_enqueteur}
                                                        </span>
                                                    </td>
                                                    <td className="px-5 py-4 text-right">
                                                        <Link
                                                            href={route('suivi-enqueteurs.menages.show', menage.id)}
                                                            className="suivi-menages-action inline-flex items-center gap-2 rounded-xl bg-gradient-to-r from-[#2F7D4F] to-[#25663F] px-4 py-2.5 text-xs font-bold text-white shadow-sm focus:outline-none focus-visible:ring-2 focus-visible:ring-[#2F7D4F] focus-visible:ring-offset-2"
                                                        >
                                                            Vérifier
                                                            <span aria-hidden="true">→</span>
                                                        </Link>
                                                    </td>
                                                </tr>
                                            );
                                        })
                                    )}
                                </tbody>
                            </table>
                        </div>

                        <div className="flex flex-wrap items-center justify-between gap-3 border-t border-[#EFE3D0] bg-[#FFFBF5] px-5 py-4 sm:px-6">
                            <p className="text-xs text-gray-500">
                                {menages.from ?? 0}–{menages.to ?? 0} sur {menages.total} ménage(s)
                            </p>
                            <div className="flex items-center gap-2">
                                <button
                                    type="button"
                                    disabled={!menages.prev_page_url}
                                    onClick={() => changerPage(menages.current_page - 1)}
                                    className="rounded-xl border border-[#E8D9C3] bg-white px-3.5 py-2 text-sm font-medium text-[#5A4635] transition hover:bg-[#FAF4EA] disabled:cursor-not-allowed disabled:opacity-40"
                                >
                                    Précédent
                                </button>
                                <span className="min-w-16 text-center text-xs font-semibold text-[#6A5947]">
                                    {menages.current_page} / {menages.last_page}
                                </span>
                                <button
                                    type="button"
                                    disabled={!menages.next_page_url}
                                    onClick={() => changerPage(menages.current_page + 1)}
                                    className="rounded-xl border border-[#E8D9C3] bg-white px-3.5 py-2 text-sm font-medium text-[#5A4635] transition hover:bg-[#FAF4EA] disabled:cursor-not-allowed disabled:opacity-40"
                                >
                                    Suivant
                                </button>
                            </div>
                        </div>
                    </section>
                </div>
            </main>
        </AuthenticatedLayout>
    );
}
