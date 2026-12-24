<?php

declare(strict_types=1);

namespace Netgen\Bundle\OpenApiIbexaBundle\EventSubscriber;

use Ibexa\Contracts\Core\Persistence\Content\Handler as ContentHandler;
use Ibexa\Contracts\Core\Persistence\Content\Location\Handler as LocationHandler;
use Ibexa\Contracts\Core\Repository\Events\Content\CopyContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\HideContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\PublishVersionEvent;
use Ibexa\Contracts\Core\Repository\Events\Content\RevealContentEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\BeforeDeleteLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\CopySubtreeEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\CreateLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\DeleteLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\HideLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\MoveSubtreeEvent;
use Ibexa\Contracts\Core\Repository\Events\Location\UnhideLocationEvent;
use Ibexa\Contracts\Core\Repository\Events\Trash\BeforeTrashEvent;
use Ibexa\Contracts\Core\Repository\Events\Trash\RecoverEvent;
use Ibexa\Contracts\Core\Repository\Events\Trash\TrashEvent;
use Ibexa\Contracts\Core\Repository\Values\Content\Relation;
use Ibexa\Contracts\HttpCache\PurgeClient\PurgeClientInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;

use function array_keys;
use function array_map;
use function array_unique;

use const PHP_INT_MAX;

/**
 * Purges reverse relations responses of all Content to which the changed Content relates.
 *
 * The response is tagged with Content listed in it, which does not cover Content that is not listed yet, nor listed
 * Content that becomes unavailable through its parent, as only the parent is purged then.
 */
final class ReverseRelationsCacheSubscriber implements EventSubscriberInterface
{
    public const TAG_PREFIX = 'rr';

    /**
     * Tags of subtrees that are being removed, by Location ID.
     *
     * @var array<int, string[]>
     */
    private array $removedSubtreeTags = [];

    public function __construct(
        private PurgeClientInterface $purgeClient,
        private ContentHandler $contentHandler,
        private LocationHandler $locationHandler,
    ) {}

    public static function getSubscribedEvents(): array
    {
        return [
            PublishVersionEvent::class => 'onContentAvailable',
            CopyContentEvent::class => 'onContentAvailable',
            HideContentEvent::class => 'onContentVisibilityChange',
            RevealContentEvent::class => 'onContentVisibilityChange',
            CreateLocationEvent::class => 'onSubtreeChange',
            HideLocationEvent::class => 'onSubtreeChange',
            UnhideLocationEvent::class => 'onSubtreeChange',
            MoveSubtreeEvent::class => 'onSubtreeChange',
            CopySubtreeEvent::class => 'onSubtreeChange',
            RecoverEvent::class => 'onSubtreeChange',
            BeforeTrashEvent::class => 'beforeSubtreeRemoval',
            BeforeDeleteLocationEvent::class => 'beforeSubtreeRemoval',
            TrashEvent::class => 'onSubtreeRemoval',
            DeleteLocationEvent::class => 'onSubtreeRemoval',
        ];
    }

    public function onContentAvailable(PublishVersionEvent|CopyContentEvent $event): void
    {
        $this->purge($this->getTags([$event->getContent()->id]));
    }

    public function onContentVisibilityChange(HideContentEvent|RevealContentEvent $event): void
    {
        $contentIds = [];

        // This also changes visibility of everything below the Locations of the Content.
        foreach ($this->locationHandler->loadLocationsByContent($event->getContentInfo()->id) as $location) {
            $contentIds = [...$contentIds, ...$this->locationHandler->loadSubtreeIds($location->id)];
        }

        $this->purge($this->getTags($contentIds));
    }

    public function onSubtreeChange(CreateLocationEvent|HideLocationEvent|UnhideLocationEvent|MoveSubtreeEvent|CopySubtreeEvent|RecoverEvent $event): void
    {
        $this->purge($this->getSubtreeTags($event->getLocation()->id));
    }

    /**
     * The subtree can't be loaded once it is removed, so its tags are collected before that.
     */
    public function beforeSubtreeRemoval(BeforeTrashEvent|BeforeDeleteLocationEvent $event): void
    {
        $locationId = $event->getLocation()->id;

        $this->removedSubtreeTags[$locationId] = $this->getSubtreeTags($locationId);
    }

    public function onSubtreeRemoval(TrashEvent|DeleteLocationEvent $event): void
    {
        $locationId = $event->getLocation()->id;
        $tags = $this->removedSubtreeTags[$locationId] ?? [];
        unset($this->removedSubtreeTags[$locationId]);

        $this->purge($tags);
    }

    /**
     * @return string[]
     */
    private function getSubtreeTags(int $locationId): array
    {
        return $this->getTags($this->locationHandler->loadSubtreeIds($locationId));
    }

    /**
     * @param array<int|string> $contentIds IDs of a subtree can be numeric strings, depending on the database driver
     *
     * @return string[]
     */
    private function getTags(array $contentIds): array
    {
        $relatedContentIds = [];

        foreach (array_unique($contentIds) as $contentId) {
            foreach ($this->contentHandler->loadRelationList((int) $contentId, PHP_INT_MAX, 0, null, Relation::FIELD) as $relation) {
                $relatedContentIds[$relation->destinationContentId] = true;
            }
        }

        return array_map(
            static fn (int $contentId): string => self::TAG_PREFIX . $contentId,
            array_keys($relatedContentIds),
        );
    }

    /**
     * @param string[] $tags
     */
    private function purge(array $tags): void
    {
        if ($tags !== []) {
            $this->purgeClient->purge($tags);
        }
    }
}
