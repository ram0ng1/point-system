<?php

declare(strict_types=1);

namespace Ramon\PointSystem\Api\Resource;

use Flarum\Api\Context;
use Flarum\Api\Endpoint;
use Flarum\Api\Resource\AbstractDatabaseResource;
use Flarum\Api\Schema;
use Flarum\Foundation\ValidationException;
use Flarum\Settings\SettingsRepositoryInterface;
use Illuminate\Database\Eloquent\Builder;
use Ramon\PointSystem\Model\GroupOffer;
use Ramon\PointSystem\Support\ItemAvailability;

/**
 * @extends AbstractDatabaseResource<GroupOffer>
 */
class GroupOfferResource extends AbstractDatabaseResource
{
    /**
     * Core builds the real resource through the container (constructor runs)
     * and a separate shell via newInstanceWithoutConstructor() only to read
     * route metadata. Injected dependencies are safe everywhere except the
     * bare body of endpoints()/fields(); every use here is inside a request-
     * time callback or scope(), which run only on the constructed instance.
     */
    public function __construct(
        protected SettingsRepositoryInterface $settings,
    ) {}

    #[\Override]
    public function type(): string
    {
        return 'point-system-group-offers';
    }

    #[\Override]
    public function model(): string
    {
        return GroupOffer::class;
    }

    /**
     * With the auto-group switch off, non-admins only see offers that are
     * available for purchase: the switch turns off automatic promotion, not
     * the group shop (issue #74). Admins keep read access in all cases so they
     * can still configure offers ahead of an enable flip.
     */
    #[\Override]
    public function scope(Builder $query, \Tobyz\JsonApiServer\Context $context): void
    {
        $actor = $context->getActor();
        if ($actor->hasPermission('pointSystem.manage')) {
            return;
        }
        if (! $this->autoGroupEnabled()) {
            $query->where('is_purchasable', true);
        }
        // Public catalog: hide unlisted / out-of-window / sold-out / group-
        // restricted offers from non-managers. Managers see everything.
        ItemAvailability::applyShopScope($query, $actor);
    }

    #[\Override]
    public function endpoints(): array
    {
        return [
            Endpoint\Index::make()->authenticated()->paginate(100, 200),
            Endpoint\Show::make()->authenticated(),
            Endpoint\Create::make()
                ->authenticated()
                ->can('pointSystem.manage')
                ->action(function (Context $context) {
                    $context->getActor()->assertCan('pointSystem.manage');
                    $attrs = (array) ($context->body()['data']['attributes'] ?? []);
                    $offer = new GroupOffer();
                    $this->fill($offer, $attrs);
                    $offer->save();
                    return $offer;
                }),
            Endpoint\Update::make()
                ->authenticated()
                ->can('pointSystem.manage')
                ->action(function (Context $context) {
                    $context->getActor()->assertCan('pointSystem.manage');
                    /** @var GroupOffer $offer */
                    $offer = GroupOffer::query()->findOrFail($context->modelId);
                    $attrs = (array) ($context->body()['data']['attributes'] ?? []);
                    $this->fill($offer, $attrs);
                    $offer->save();
                    return $offer;
                }),
            Endpoint\Delete::make()
                ->authenticated()
                ->can('pointSystem.manage')
                ->action(function (Context $context) {
                    $context->getActor()->assertCan('pointSystem.manage');
                    /** @var GroupOffer $offer */
                    $offer = GroupOffer::query()->findOrFail($context->modelId);
                    $offer->delete();
                    return null;
                }),
        ];
    }

    protected function autoGroupEnabled(): bool
    {
        return (bool) $this->settings->get('point-system.auto_group_enabled', true);
    }

    #[\Override]
    public function fields(): array
    {
        $managerOnly = fn (GroupOffer $o, \Flarum\Api\Context $context) =>
            $context->getActor()->hasPermission('pointSystem.manage');

        return array_merge([
            Schema\Integer::make('groupId')->property('group_id')->writable($managerOnly),
            Schema\Integer::make('pointsRequired')->property('points_required')->writable($managerOnly),
            Schema\Integer::make('price')->property('price')->writable($managerOnly),
            Schema\Boolean::make('isAuto')->property('is_auto')->writable($managerOnly),
            Schema\Boolean::make('isPurchasable')->property('is_purchasable')->writable($managerOnly),
            Schema\Boolean::make('isEnabled')->property('is_enabled')->writable($managerOnly),
            Schema\Relationship\ToOne::make('group')
                ->type('groups')
                ->includable(),
        ], AvailabilityFields::fields());
    }

    protected function fill(GroupOffer $offer, array $attrs): void
    {
        if (isset($attrs['groupId'])) {
            $offer->group_id = (int) $attrs['groupId'];
        }
        if (! $offer->group_id) {
            throw new ValidationException(['groupId' => 'Required']);
        }
        if (isset($attrs['pointsRequired'])) {
            $offer->points_required = max(0, (int) $attrs['pointsRequired']);
        }
        if (isset($attrs['price'])) {
            $offer->price = max(0, (int) $attrs['price']);
        }
        if (array_key_exists('isAuto', $attrs)) {
            $offer->is_auto = (bool) $attrs['isAuto'];
        }
        if (array_key_exists('isPurchasable', $attrs)) {
            $offer->is_purchasable = (bool) $attrs['isPurchasable'];
        }
        if (array_key_exists('isEnabled', $attrs)) {
            $offer->is_enabled = (bool) $attrs['isEnabled'];
        }

        ItemAvailability::fillFromAttrs($offer, $attrs);

        // Restringir a oferta ao próprio grupo que ela concede é uma trava
        // que ninguém consegue abrir: só quem já está no grupo veria a
        // oferta, e essa pessoa não precisa dela. O seletor de "grupos
        // permitidos" do admin lista todos os grupos, então marcar o grupo da
        // oferta ali sumia com ela da loja para todo mundo (issue #74).
        $offer->allowed_group_ids = GroupOffer::withoutOwnGroup($offer->allowed_group_ids, (int) $offer->group_id);
    }
}
