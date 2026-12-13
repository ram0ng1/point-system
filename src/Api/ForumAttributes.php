<?php

declare(strict_types=1);

namespace Ramon\PointSystem\Api;

use Flarum\Api\Context;
use Flarum\Api\Schema;
use Flarum\Extension\ExtensionManager;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Ramon\PointSystem\FeatureGate;
use Ramon\PointSystem\Model\AvatarDecoration;
use Ramon\PointSystem\Model\CoverDecoration;
use Ramon\PointSystem\Model\GroupOffer;
use Ramon\PointSystem\Model\NameDecoration;
use Ramon\PointSystem\Model\PostHighlightDecoration;
use Ramon\PointSystem\Model\ShopClaim;
use Ramon\PointSystem\Model\TitleDecoration;
use Ramon\PointSystem\Support\CssSanitizer;
use Ramon\PointSystem\Support\ItemAvailability;
use Ramon\PointSystem\Support\SubmissionColumns;
use Ramon\PointSystem\Support\SubmissionScope;

/**
 * Adds the catalog of enabled decorations to the forum payload so they can be
 * rendered on any page (post stream, user card, etc.) without an extra
 * round-trip — `injectNameDecorationStyles` (js/src/forum/index.tsx) precisa do
 * par slug/customCss globalmente, não só na rota da loja.
 *
 * Cada catálogo é limitado a {@see self::CATALOG_LIMIT}. A justificativa
 * original ("o catálogo é pequeno, curado por admin") deixou de valer com
 * submissões de usuário; o teto mantém o payload previsível e o frontend
 * anuncia o corte via `pointSystemCatalogLimit`.
 *
 * Decoration catalogs use {@see ItemAvailability::applyShopOrOwnedScope}: the
 * public shop sees only enabled / listed / in-window / unrestricted items, but
 * a user that already OWNS an item keeps seeing it even after the admin
 * disables, unlists, or lets it expire. Each item also ships an `isAvailable`
 * boolean so the shop UI can filter the "buyable" grid down to active items
 * while the "My decorations" page still shows everything owned.
 *
 * Group offers don't have a ShopClaim equivalent (membership lives in the
 * group_user pivot) so they keep the original is_enabled + shop-scope path.
 *
 * Note on customCss fields: although these strings are sanitized on WRITE
 * inside each decoration resource, we re-run {@see CssSanitizer::sanitize}
 * on EMIT here as defense-in-depth (CLAUDE.md §21). Rationale: admin-account
 * compromise is part of the threat model, and rows that pre-date the write
 * sanitizer (or that come from a direct DB edit) are normalized to the same
 * allowlist before being serialized into the forum payload.
 */
class ForumAttributes
{
    public function __construct(
        protected SettingsRepositoryInterface $settings,
        protected FeatureGate $features,
        protected ExtensionManager $extensions,
    ) {}

    /**
     * Teto de itens por catálogo no payload do fórum.
     *
     * Estes seis arrays viajam em TODA página, para TODO visitante — inclusive
     * guest. O docblock da classe justificava a carga total com "o catálogo é
     * pequeno (curado por admin)", premissa que caiu quando `user_submissions`
     * passou a deixar usuários criarem decorações: sem teto o payload cresce
     * junto com a fila de submissões aprovadas.
     *
     * 200 é o mesmo teto máximo dos endpoints JSON:API (`paginate(100, 200)`),
     * então o caminho de bootstrap e o paginado passam a concordar. O frontend
     * compara `length >= pointSystemCatalogLimit` para avisar que a lista veio
     * cortada — truncar em silêncio é o que §40.6 proíbe.
     */
    public const CATALOG_LIMIT = 200;

    /**
     * Cache por-ator dos IDs possuídos agrupados por tipo. Carregado em UMA
     * query (`SELECT item_type, item_id FROM shop_claims WHERE user_id = ?`)
     * na primeira leitura e reusado pelos cinco fields de decoração. Sem
     * isto a página de bootstrap dispara 5 lookups `ShopClaim` redundantes.
     * Chave inclui `0` para guest (sempre vazio).
     *
     * @var array<int, array<string, int[]>>
     */
    private array $ownedByActor = [];

    public function __invoke(): array
    {
        // The submission columns (`status`, `creator_id`) ship with the
        // 2026_05_16_000004 migration. If an admin upgrades the code BEFORE
        // running `php flarum migrate`, accessing those properties on a
        // pre-migration model still works (Eloquent treats them as null),
        // but the SubmissionScope SQL filter and the `with('creator')` load
        // would crash. SubmissionScope already detects this and self-skips;
        // we mirror that check here so the serializer doesn't ship bogus
        // creator data when the columns aren't there yet.
        $serializeAvailability = static function ($d, $actor): array {
            $hasCreator = isset($d->attributes['creator_id']) || array_key_exists('creator_id', $d->getAttributes());
            $creator = $hasCreator && $d->creator_id ? $d->creator : null;
            return [
                'isEnabled'        => (bool) ($d->is_enabled ?? true),
                'isAvailable'      => ItemAvailability::reasonNotClaimable($d, $actor) === null,
                'maxClaims'        => $d->max_claims !== null ? (int) $d->max_claims : null,
                'claimCount'       => (int) ($d->claim_count ?? 0),
                'availableFrom'    => optional($d->available_from)?->toIso8601String(),
                'availableUntil'   => optional($d->available_until)?->toIso8601String(),
                'isListed'         => (bool) ($d->is_listed ?? true),
                'allowedGroupIds'  => ItemAvailability::allowedGroupIds($d) ?? [],
                'status'           => (string) ($d->status ?? 'approved'),
                'creatorId'        => $hasCreator && $d->creator_id !== null ? (int) $d->creator_id : null,
                'creatorUsername'  => $creator ? (string) $creator->username : null,
                'creatorDisplayName' => $creator ? (string) ($creator->display_name ?? $creator->username) : null,
                'creatorAvatarUrl' => $creator && $creator->avatar_url ? (string) $creator->avatar_url : null,
            ];
        };

        $scopeFor = function (Builder $q, Context $context, string $itemType): Builder {
            $actor = $context->getActor();
            // `creator_id` e `status` chegam na mesma migration, então a
            // sondagem de schema é uma só para os dois usos (§38.6) e fica
            // memoizada em SubmissionColumns.
            if (SubmissionColumns::ready($q->getModel())) {
                $q->with('creator');
            }
            // Owned IDs vêm pré-carregados (1 query agrupada por actor) em vez
            // de 5 SELECTs ShopClaim por page-load.
            $ownedIds = $this->ownedIdsForActor($actor)[$itemType] ?? [];
            ItemAvailability::applyShopOrOwnedScope($q, $actor, $itemType, $ownedIds);
            SubmissionScope::apply($q, $actor);
            return $q;
        };

        // Group offers keep the older shop-scope path: there's no per-user
        // "ownership" of an offer (the user is in the group or not), so
        // disabling an offer should be safe to do — current members keep
        // their group membership independently of the offer row's state.
        $scopeForOffers = function (Builder $q, Context $context): Builder {
            $q->where('is_enabled', true);
            ItemAvailability::applyShopScope($q, $context->getActor());
            return $q;
        };

        return [
            Schema\Arr::make('pointSystemAvatarDecorations')
                ->get(function ($_, Context $context) use ($serializeAvailability, $scopeFor) {
                    if (! $this->features->isEnabled(ShopClaim::TYPE_AVATAR)) {
                        return [];
                    }
                    $actor = $context->getActor();
                    return $scopeFor(AvatarDecoration::query(), $context, ShopClaim::TYPE_AVATAR)
                        ->orderBy('sort')
                        ->orderBy('id')
                        ->limit(self::CATALOG_LIMIT)
                        ->get()
                        ->map(fn (AvatarDecoration $d) => array_merge([
                            'id' => $d->id,
                            'name' => $d->name,
                            'description' => $d->description,
                            'imagePath' => $d->image_path,
                            'imageUrl' => $d->image_url,
                            'isAnimated' => (bool) $d->is_animated,
                            'price' => (int) $d->price,
                        ], $serializeAvailability($d, $actor)))
                        ->toArray();
                }),

            Schema\Arr::make('pointSystemNameDecorations')
                ->get(function ($_, Context $context) use ($serializeAvailability, $scopeFor) {
                    if (! $this->features->isEnabled(ShopClaim::TYPE_NAME)) {
                        return [];
                    }
                    $actor = $context->getActor();
                    return $scopeFor(NameDecoration::query(), $context, ShopClaim::TYPE_NAME)
                        ->orderBy('sort')
                        ->orderBy('id')
                        ->limit(self::CATALOG_LIMIT)
                        ->get()
                        ->map(fn (NameDecoration $d) => array_merge([
                            'id' => $d->id,
                            'name' => $d->name,
                            'slug' => $d->slug,
                            'description' => $d->description,
                            'preset' => $d->preset,
                            'customCss' => CssSanitizer::sanitize($d->custom_css),
                            'price' => (int) $d->price,
                        ], $serializeAvailability($d, $actor)))
                        ->toArray();
                }),

            Schema\Arr::make('pointSystemCoverDecorations')
                ->get(function ($_, Context $context) use ($serializeAvailability, $scopeFor) {
                    if (! $this->features->isEnabled(ShopClaim::TYPE_COVER)) {
                        return [];
                    }
                    $actor = $context->getActor();
                    return $scopeFor(CoverDecoration::query(), $context, ShopClaim::TYPE_COVER)
                        ->orderBy('sort')
                        ->orderBy('id')
                        ->limit(self::CATALOG_LIMIT)
                        ->get()
                        ->map(fn (CoverDecoration $d) => array_merge([
                            'id' => $d->id,
                            'name' => $d->name,
                            'description' => $d->description,
                            'imagePath' => $d->image_path,
                            'imageUrl' => $d->image_url,
                            'isAnimated' => (bool) $d->is_animated,
                            'price' => (int) $d->price,
                        ], $serializeAvailability($d, $actor)))
                        ->toArray();
                }),

            Schema\Arr::make('pointSystemTitleDecorations')
                ->get(function ($_, Context $context) use ($serializeAvailability, $scopeFor) {
                    if (! $this->features->isEnabled(ShopClaim::TYPE_TITLE)) {
                        return [];
                    }
                    $actor = $context->getActor();
                    return $scopeFor(TitleDecoration::query(), $context, ShopClaim::TYPE_TITLE)
                        ->orderBy('sort')
                        ->orderBy('id')
                        ->limit(self::CATALOG_LIMIT)
                        ->get()
                        ->map(fn (TitleDecoration $d) => array_merge([
                            'id' => $d->id,
                            'name' => $d->name,
                            'slug' => $d->slug,
                            'description' => $d->description,
                            'titleText' => $d->title_text,
                            'color' => $d->color,
                            'customCss' => CssSanitizer::sanitize($d->custom_css),
                            'price' => (int) $d->price,
                        ], $serializeAvailability($d, $actor)))
                        ->toArray();
                }),

            Schema\Arr::make('pointSystemPostHighlightDecorations')
                ->get(function ($_, Context $context) use ($serializeAvailability, $scopeFor) {
                    if (! $this->features->isEnabled(ShopClaim::TYPE_POST_HL)) {
                        return [];
                    }
                    $actor = $context->getActor();
                    return $scopeFor(PostHighlightDecoration::query(), $context, ShopClaim::TYPE_POST_HL)
                        ->orderBy('sort')
                        ->orderBy('id')
                        ->limit(self::CATALOG_LIMIT)
                        ->get()
                        ->map(fn (PostHighlightDecoration $d) => array_merge([
                            'id' => $d->id,
                            'name' => $d->name,
                            'slug' => $d->slug,
                            'description' => $d->description,
                            'preset' => $d->preset,
                            'customCss' => CssSanitizer::sanitize($d->custom_css),
                            'price' => (int) $d->price,
                        ], $serializeAvailability($d, $actor)))
                        ->toArray();
                }),

            // Group offers shown on the Rewards page. Each offer can be
            // unlocked via auto-attach (lifetime threshold), explicit purchase
            // (balance deduction), or both — the UI uses the flags to render
            // the right CTA per card.
            //
            // A chave `auto_group_enabled` desliga só a promoção AUTOMÁTICA
            // (é o que o rótulo e a ajuda dela dizem no admin). Antes ela
            // escondia o catálogo inteiro, inclusive ofertas à venda, e a aba
            // de grupos sumia da loja sem aviso (issue #74). Com ela desligada,
            // ofertas só automáticas saem do payload e as que também estão à
            // venda seguem compráveis, sem o caminho automático.
            Schema\Arr::make('pointSystemGroupOffers')
                ->get(function ($_, Context $context) use ($serializeAvailability, $scopeForOffers) {
                    $autoOn = (bool) $this->settings->get('point-system.auto_group_enabled', true);
                    $actor = $context->getActor();
                    $query = $scopeForOffers(GroupOffer::query()->with('group'), $context);
                    if (! $autoOn) {
                        $query->where('is_purchasable', true);
                    }
                    return $query
                        ->orderBy('points_required')
                        ->limit(self::CATALOG_LIMIT)
                        ->get()
                        ->map(fn (GroupOffer $o) => array_merge([
                            'id' => $o->id,
                            'groupId' => $o->group_id,
                            'groupName' => optional($o->group)->name_plural ?: optional($o->group)->name_singular,
                            'groupColor' => optional($o->group)->color,
                            'groupIcon' => optional($o->group)->icon,
                            'pointsRequired' => (int) $o->points_required,
                            'price' => (int) $o->price,
                            'isAuto' => $autoOn && (bool) $o->is_auto,
                            'isPurchasable' => (bool) $o->is_purchasable,
                        ], $serializeAvailability($o, $actor)))
                        ->toArray();
                }),

            // Teto aplicado aos seis catálogos acima. O frontend compara
            // `items.length >= este valor` para avisar que a lista veio
            // cortada — sem isto o corte seria silencioso (§40.6).
            Schema\Integer::make('pointSystemCatalogLimit')
                ->get(fn () => self::CATALOG_LIMIT),

            // Per-user permissions exposed to the frontend so we can gate the
            // nav entry, the Rewards page itself, and the claim button.
            //
            // NÃO dependem da chave geral: com a concessão desligada a loja
            // segue aberta para gastar o saldo que o usuário já tem.
            Schema\Boolean::make('pointSystemCanViewShop')
                ->get(fn ($_, Context $context) => $context->getActor()->hasPermission('pointSystem.viewShop')),

            Schema\Boolean::make('pointSystemCanClaim')
                ->get(fn ($_, Context $context) => $context->getActor()->hasPermission('pointSystem.claim')),

            Schema\Boolean::make('pointSystemCanManage')
                ->get(fn ($_, Context $context) => $context->getActor()->hasPermission('pointSystem.manage')),

            // Trade subsystem — exposes both the master toggle (so the UI
            // can hide the "Trade" button forum-wide) and the per-actor
            // permission (so the UI hides the button for users in groups
            // the admin hasn't authorized). The frontend must check BOTH:
            //   pointSystemTradeEnabled && pointSystemCanTrade
            Schema\Boolean::make('pointSystemTradeEnabled')
                ->get(fn () => $this->features->isTradeEnabled()),

            Schema\Boolean::make('pointSystemCanTrade')
                ->get(fn ($_, Context $context) =>
                    $this->features->isTradeEnabled()
                    && $context->getActor()->hasPermission('pointSystem.trade')
                ),

            /*
             * Diz ao painel "Como ganhar pontos" se as regras de curtida
             * valem neste fórum. As duas configurações ficam salvas mesmo
             * sem flarum/likes instalado — anunciá-las assim mesmo faria o
             * painel prometer pontos que nenhum listener concede.
             */
            /*
             * Regras automáticas ligadas? O painel "Como ganhar pontos" troca
             * a lista de regras pela mensagem correspondente com base neste
             * campo, em vez de deduzir pelos valores das configurações — que
             * continuam salvos e não dizem nada sobre o listener estar ativo.
             *
             * Falso também quando a chave geral está desligada; aí o painel
             * usa a mensagem de sistema desligado, mais específica, decidida
             * no frontend a partir de `pointSystem.enabled`.
             */
            Schema\Boolean::make('pointSystemAutoAwardsEnabled')
                ->get(fn () => $this->features->areAutoAwardsEnabled()),

            Schema\Boolean::make('pointSystemLikesEnabled')
                ->get(fn () => $this->extensions->isEnabled('flarum-likes')),

            // User-submission feature: master toggle exposure. The "Submit
            // decoration" CTA on the forum reads this; the JSON:API Create
            // endpoint enforces it server-side too. Authenticated-only —
            // guests never see the submit option.
            Schema\Boolean::make('pointSystemUserSubmissionsEnabled')
                ->get(fn () => $this->features->isUserSubmissionsEnabled()),
        ];
    }

    /**
     * Devolve o mapa `[itemType => int[]]` de IDs possuídos pelo ator,
     * carregado em UMA query e cacheado para o resto do request. Guests
     * obtêm `[]` cacheado em chave 0 — evita repetir o no-op.
     *
     * @return array<string, int[]>
     */
    private function ownedIdsForActor($actor): array
    {
        $key = $actor && method_exists($actor, 'getKey') ? (int) ($actor->getKey() ?? 0) : 0;
        return $this->ownedByActor[$key] ??= ItemAvailability::ownedIdsByType(
            $actor instanceof \Flarum\User\User ? $actor : null,
        );
    }
}
