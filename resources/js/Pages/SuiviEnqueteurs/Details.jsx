import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout';
import { Head, Link, router, useForm, usePage } from '@inertiajs/react';
import { useState } from 'react';

const TYPES = {
    parcelle: 'Parcelle',
    reponse: 'Réponse',
};

const STATUTS = {
    a_traiter: 'En attente de validation',
    traite: 'Confirmée / attribuée',
};

const dateFr = (valeur) =>
    valeur
        ? new Date(valeur).toLocaleString('fr-FR', {
              dateStyle: 'medium',
              timeStyle: 'short',
          })
        : '—';

function ActionDonnee({ donnee, enqueteur, enqueteursCibles }) {
    const reaffectation = useForm({ enqueteur_id: String(enqueteur.id) });
    const confirmation = useForm({});

    const confirmer = (event) => {
        event.preventDefault();
        if (!window.confirm('Confirmer cette donnée et l’attribuer à cet enquêteur ?')) return;

        confirmation.post(
            route('suivi-enqueteurs.donnees.confirmer', [enqueteur.id, donnee.id]),
            { preserveScroll: true },
        );
    };

    const reouvrir = (event) => {
        event.preventDefault();
        if (!window.confirm('Annuler cette confirmation et remettre la donnée en attente ?')) return;

        reaffectation.post(
            route('suivi-enqueteurs.donnees.reouvrir', [enqueteur.id, donnee.id]),
            { preserveScroll: true },
        );
    };

    if (!donnee.menage) {
        return <span className="text-xs text-gray-400">Source hors de votre périmètre</span>;
    }

    return (
        <div className="flex min-w-56 flex-col items-start gap-2">
            {donnee.menage.peut_modifier ? (
                <Link
                    href={
                        donnee.type === 'parcelle'
                            ? route('menages.parcelles.edit', [donnee.menage.id, donnee.source_id])
                            : route('menages.show', donnee.menage.id)
                    }
                    className="text-xs font-semibold text-blue-700 hover:text-blue-900 hover:underline"
                >
                    {donnee.type === 'parcelle' ? 'Modifier la parcelle' : 'Voir / modifier la réponse'}
                </Link>
            ) : (
                <Link
                    href={route('menages.show', donnee.menage.id)}
                    className="text-xs font-semibold text-gray-600 hover:text-gray-900 hover:underline"
                >
                    Voir le ménage
                </Link>
            )}

            {donnee.statut === 'a_traiter' && enqueteur.actif && (
                <form onSubmit={confirmer}>
                    <button
                        type="submit"
                        disabled={confirmation.processing}
                        className="rounded-lg bg-blue-700 px-3 py-1.5 text-xs font-semibold text-white hover:bg-blue-800 disabled:opacity-50"
                    >
                        {confirmation.processing ? 'Validation…' : 'Confirmer'}
                    </button>
                </form>
            )}

            {enqueteursCibles.length > 0 && (
                <form onSubmit={reouvrir} className="flex flex-wrap items-center gap-2">
                    <select
                        aria-label={`Nouvel enquêteur pour la donnée ${donnee.id}`}
                        value={reaffectation.data.enqueteur_id}
                        onChange={(event) => reaffectation.setData('enqueteur_id', event.target.value)}
                        className="max-w-40 rounded-lg border-gray-200 py-1.5 text-xs"
                    >
                        {enqueteursCibles.map((cible) => (
                            <option key={cible.id} value={cible.id}>
                                {cible.name}
                            </option>
                        ))}
                    </select>
                    <button
                        type="submit"
                        disabled={reaffectation.processing}
                        className="rounded-lg border border-amber-300 bg-amber-50 px-3 py-1.5 text-xs font-semibold text-amber-800 hover:bg-amber-100 disabled:opacity-50"
                    >
                        {reaffectation.processing
                            ? 'Mise à jour…'
                            : donnee.statut === 'traite'
                              ? 'Annuler / réaffecter'
                              : 'Corriger le destinataire'}
                    </button>
                </form>
            )}
        </div>
    );
}

export default function Details({
    enqueteur,
    donnees,
    enqueteursCibles,
    filtres,
    totaux,
}) {
    const { props } = usePage();
    const [form, setForm] = useState(filtres);
    const erreurs = Object.values(props.errors ?? {}).flat();

    const appliquerFiltres = (event) => {
        event.preventDefault();
        router.get(
            route('suivi-enqueteurs.show', enqueteur.id),
            Object.fromEntries(
                Object.entries(form).filter(([, valeur]) => valeur !== '' && valeur != null),
            ),
            { preserveState: true, preserveScroll: true, replace: true },
        );
    };

    const changerPage = (page) => {
        router.get(
            route('suivi-enqueteurs.show', enqueteur.id),
            { ...filtres, page },
            { preserveState: true, preserveScroll: true },
        );
    };

    return (
        <AuthenticatedLayout
            header={
                <h2 className="text-xl font-semibold leading-tight text-gray-800">
                    Détail du suivi enquêteur
                </h2>
            }
        >
            <Head title={`Suivi — ${enqueteur.name}`} />

            <div className="mx-auto max-w-7xl space-y-6 px-4 py-8 sm:px-6 lg:px-8">
                <div className="flex flex-wrap items-start justify-between gap-4">
                    <div>
                        <Link
                            href={route('suivi-enqueteurs.index')}
                            className="text-sm font-semibold text-blue-700 hover:underline"
                        >
                            ← Retour au suivi des enquêteurs
                        </Link>
                        <h1 className="mt-3 text-2xl font-bold text-gray-900">{enqueteur.name}</h1>
                        <p className="mt-1 text-sm text-gray-500">
                            ID #{enqueteur.id} · {enqueteur.email}
                        </p>
                    </div>
                    <span
                        className={`rounded-full px-3 py-1 text-xs font-semibold ${
                            enqueteur.actif
                                ? 'bg-green-50 text-green-700'
                                : 'bg-gray-100 text-gray-600'
                        }`}
                    >
                        {enqueteur.actif ? 'Compte actif' : 'Compte désactivé'}
                    </span>
                </div>

                {props.flash?.succes && (
                    <div className="rounded-xl bg-green-50 p-4 text-sm text-green-800 ring-1 ring-green-200">
                        {props.flash.succes}
                    </div>
                )}
                {erreurs.length > 0 && (
                    <div className="rounded-xl bg-red-50 p-4 text-sm text-red-800 ring-1 ring-red-200" role="alert">
                        {erreurs[0]}
                    </div>
                )}

                <section className="grid gap-3 sm:grid-cols-2 lg:grid-cols-5">
                    {[
                        ['Données visibles', totaux.total],
                        ['Parcelles à traiter', totaux.parcelles_a_traiter],
                        ['Parcelles confirmées', totaux.parcelles_traitees],
                        ['Réponses à traiter', totaux.reponses_a_traiter],
                        ['Réponses confirmées', totaux.reponses_traitees],
                    ].map(([label, valeur]) => (
                        <div key={label} className="rounded-xl border border-gray-100 bg-white p-4 shadow-sm">
                            <p className="text-xs font-medium text-gray-500">{label}</p>
                            <p className="mt-2 text-2xl font-bold text-gray-900">{valeur}</p>
                        </div>
                    ))}
                </section>

                <section className="rounded-2xl border border-gray-100 bg-white p-5 shadow-sm">
                    <form onSubmit={appliquerFiltres} className="flex flex-wrap items-end gap-3">
                        <div>
                            <label htmlFor="type" className="mb-1 block text-xs font-semibold text-gray-500">
                                Type de donnée
                            </label>
                            <select
                                id="type"
                                value={form.type}
                                onChange={(event) => setForm((precedent) => ({ ...precedent, type: event.target.value }))}
                                className="rounded-lg border-gray-200 text-sm"
                            >
                                <option value="">Tous les types</option>
                                <option value="parcelle">Parcelles</option>
                                <option value="reponse">Réponses</option>
                            </select>
                        </div>
                        <div>
                            <label htmlFor="statut" className="mb-1 block text-xs font-semibold text-gray-500">
                                État de traitement
                            </label>
                            <select
                                id="statut"
                                value={form.statut}
                                onChange={(event) => setForm((precedent) => ({ ...precedent, statut: event.target.value }))}
                                className="rounded-lg border-gray-200 text-sm"
                            >
                                <option value="">Tous les états</option>
                                <option value="a_traiter">À traiter</option>
                                <option value="traite">Traitées</option>
                            </select>
                        </div>
                        <button
                            type="submit"
                            className="rounded-lg bg-blue-700 px-4 py-2 text-sm font-semibold text-white hover:bg-blue-800"
                        >
                            Filtrer
                        </button>
                        <Link
                            href={route('suivi-enqueteurs.show', enqueteur.id)}
                            className="rounded-lg border border-gray-200 px-4 py-2 text-sm font-semibold text-gray-600 hover:bg-gray-50"
                        >
                            Réinitialiser
                        </Link>
                    </form>
                </section>

                <section className="overflow-hidden rounded-2xl border border-gray-100 bg-white shadow-sm">
                    <div className="border-b border-gray-100 px-5 py-4">
                        <h2 className="font-semibold text-gray-900">Données de la file</h2>
                        <p className="mt-1 text-xs text-gray-500">
                            La confirmation attribue la source. Une correction retire l’ancienne attribution si nécessaire, puis remet la donnée en attente pour l’enquêteur choisi.
                        </p>
                    </div>
                    <div className="overflow-x-auto">
                        <table className="min-w-[900px] w-full divide-y divide-gray-100 text-left text-sm">
                            <thead className="bg-gray-50 text-xs uppercase tracking-wide text-gray-500">
                                <tr>
                                    <th className="px-5 py-3">Donnée</th>
                                    <th className="px-5 py-3">Ménage associé</th>
                                    <th className="px-5 py-3">État / dates</th>
                                    <th className="px-5 py-3">Actions</th>
                                </tr>
                            </thead>
                            <tbody className="divide-y divide-gray-100">
                                {donnees.data.length === 0 ? (
                                    <tr>
                                        <td colSpan="4" className="px-5 py-12 text-center text-gray-500">
                                            Aucune donnée ne correspond à ces filtres.
                                        </td>
                                    </tr>
                                ) : (
                                    donnees.data.map((donnee) => (
                                        <tr key={donnee.id} className="align-top hover:bg-gray-50/70">
                                            <td className="px-5 py-4">
                                                <p className="font-semibold text-gray-900">
                                                    {TYPES[donnee.type] ?? donnee.type}
                                                </p>
                                                <p className="mt-1 text-xs text-gray-500">
                                                    File #{donnee.id} · Source #{donnee.source_id}
                                                </p>
                                            </td>
                                            <td className="px-5 py-4">
                                                {donnee.menage ? (
                                                    <>
                                                        <p className="font-medium text-gray-800">
                                                            {donnee.menage.code_menage ?? `Ménage #${donnee.menage.id}`}
                                                        </p>
                                                        <p className="mt-1 text-xs text-gray-500">
                                                            {donnee.menage.prenom_chef_menage} {donnee.menage.nom_chef_menage}
                                                        </p>
                                                    </>
                                                ) : (
                                                    <span className="text-xs text-gray-400">
                                                        Ménage supprimé ou hors de votre périmètre
                                                    </span>
                                                )}
                                            </td>
                                            <td className="px-5 py-4">
                                                <span
                                                    className={`inline-flex rounded-full px-2.5 py-1 text-xs font-semibold ${
                                                        donnee.statut === 'a_traiter'
                                                            ? 'bg-amber-50 text-amber-800'
                                                            : 'bg-green-50 text-green-700'
                                                    }`}
                                                >
                                                    {STATUTS[donnee.statut] ?? donnee.statut}
                                                </span>
                                                <p className="mt-2 text-xs text-gray-500">
                                                    Créée : {dateFr(donnee.created_at)}
                                                </p>
                                                {donnee.traite_at && (
                                                    <div className="mt-2 text-xs text-gray-500">
                                                        <p>
                                                            {donnee.statut === 'traite'
                                                                ? 'Confirmée'
                                                                : 'Dernière confirmation'} : {dateFr(donnee.traite_at)}
                                                        </p>
                                                        {donnee.valide_par?.name && (
                                                            <p className="mt-1">
                                                                Par : {donnee.valide_par.name}
                                                            </p>
                                                        )}
                                                    </div>
                                                )}
                                            </td>
                                            <td className="px-5 py-4">
                                                <ActionDonnee
                                                    donnee={donnee}
                                                    enqueteur={enqueteur}
                                                    enqueteursCibles={enqueteursCibles}
                                                />
                                            </td>
                                        </tr>
                                    ))
                                )}
                            </tbody>
                        </table>
                    </div>
                    <div className="flex flex-wrap items-center justify-between gap-3 border-t border-gray-100 bg-gray-50/60 px-5 py-4">
                        <p className="text-xs text-gray-500">
                            {donnees.from ?? 0}–{donnees.to ?? 0} sur {donnees.total} donnée(s)
                        </p>
                        <div className="flex items-center gap-2">
                            <button
                                type="button"
                                disabled={!donnees.prev_page_url}
                                onClick={() => changerPage(donnees.current_page - 1)}
                                className="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm disabled:opacity-40"
                            >
                                Précédent
                            </button>
                            <span className="text-xs text-gray-500">
                                {donnees.current_page} / {donnees.last_page}
                            </span>
                            <button
                                type="button"
                                disabled={!donnees.next_page_url}
                                onClick={() => changerPage(donnees.current_page + 1)}
                                className="rounded-lg border border-gray-200 bg-white px-3 py-2 text-sm disabled:opacity-40"
                            >
                                Suivant
                            </button>
                        </div>
                    </div>
                </section>
            </div>
        </AuthenticatedLayout>
    );
}
