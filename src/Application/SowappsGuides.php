<?php
/** @author Florent HAZARD <f.hazard@sowapps.com> */
declare(strict_types=1);

namespace Sowapps\SoHub\Application;

/** Published reading material. Append editions so existing selections stay pinned. */
final class SowappsGuides
{
    public const array EDITIONS = [
        'plans' => [
            1 => [
                'en'=>'Lead with the objective in bold. List each outcome and its duration in a table. Close with the total effort and expected progress.',
                'fr'=>'Présenter l’objectif en gras. Indiquer chaque résultat et sa durée dans un tableau. Conclure par l’effort total et la progression prévue.',
            ],
            2 => [
                'en'=>'Lead with the objective in bold. Use one table with a name, observable outcome and duration for each lot. Specify guarantees, exclusions and dependencies. Close with total effort and progress from baseline to target in bold. For a revision, explain changes and name the decision that would start work.',
                'fr'=>'Présenter l’objectif en gras. Donner dans un seul tableau le nom de chaque lot, un résultat observable et sa durée. Préciser les garanties, les limites et les dépendances. Conclure en gras par le temps total et la progression prévue depuis le point de départ. En cas de révision, expliquer les changements et préciser la décision attendue pour commencer.',
            ],
        ],
        'night' => [1 => [
            'en'=>'Where local rules support night plans, PN previews a plan without scheduling it. GO starts the displayed plan immediately. GO Nuit (GON) schedules one start at 23:00 that evening for the exact night plan. EN checks the schedule. AN cancels only a pending reservation. Unclear plan, date or conflicting reservation? Clarify before acting. Reading this guide enables no command.',
            'fr'=>'Si le projet prévoit des plans de nuit, PN affiche un aperçu sans réservation. GO lance immédiatement le plan affiché. GO Nuit (GON) réserve un seul départ à 23 h ce soir pour le plan de nuit précis. EN consulte la programmation. AN annule uniquement une réservation en attente. En cas de doute sur le plan, la date ou une autre réservation, clarifier avant d’agir. Ce guide n’active aucune commande.',
        ]],
        'documentation' => [1 => [
            'en'=>'Record the request, its source, date and intended audience. Document verified behavior beside a reproducible success and refusal. Keep unresolved cases in the target with their next check. Link the authoritative definition. When a decision changes, identify its author, reason and predecessor.',
            'fr'=>'Préciser la demande, sa source, sa date et son public. Associer au comportement vérifié un succès et un refus reproductibles. Conserver les écarts dans la cible avec le prochain contrôle. Renvoyer à la définition de référence. Lors d’un changement, indiquer qui décide, pourquoi et quelle décision est remplacée.',
        ]],
        'php' => [1 => [
            'en'=>'Use strict types. Validate input at the boundary, including missing and unexpected fields. Put business decisions in a small typed service and isolate persistence behind an interface. Bind SQL values. Test the service with a substitute, then exercise the real adapter with a valid change and a stale revision. Check that refusal leaves stored data intact.',
            'fr'=>'Activer le typage strict. Valider les entrées à la frontière, y compris les champs manquants ou inattendus. Confier la décision métier à un service typé et isoler la persistance derrière une interface. Lier les paramètres SQL. Tester le service avec un substitut, puis l’adaptateur réel avec une modification valide et une révision périmée. Vérifier que le refus laisse les données intactes.',
        ]],
    ];

    /** Only explicit selections are visible to device readers. Never substitute the newest text. */
    public static function selected(array $versions): array
    {
        $selected = [];
        foreach ($versions as $module=>$version) {
            $text = self::EDITIONS[$module][$version] ?? null;
            if ($text) $selected[] = ['module'=>$module, 'version'=>$version, 'text'=>$text];
        }
        return $selected;
    }
}
