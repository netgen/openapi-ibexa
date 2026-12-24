<?php

declare(strict_types=1);

namespace Netgen\Bundle\OpenApiIbexaBundle\Tests\Controller;

use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\HttpCache\Handler\TagHandler;
use Netgen\Bundle\OpenApiIbexaBundle\Controller\ContentReverseRelations;
use Netgen\IbexaSiteApi\API\Values\Content;
use Netgen\IbexaSiteApi\API\Values\ContentInfo;
use Netgen\OpenApiIbexa\Page\Output\OutputVisitor;
use Netgen\OpenApiIbexa\Page\Output\Visitor\ContentListVisitor;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ContentReverseRelationsTest extends TestCase
{
    /**
     * An empty list has no Content to be tagged with, but still has to be purged when a relation is added.
     */
    public function testTagsEmptyResponse(): void
    {
        $contentInfo = self::createStub(ContentInfo::class);
        $contentInfo->method('__get')->willReturnMap([['id', 897]]);

        $content = self::createStub(Content::class);
        $content->method('__get')->willReturnMap([['contentInfo', $contentInfo]]);
        $content->method('filterReverseFieldRelations')->willReturn(new Pagerfanta(new ArrayAdapter([])));

        $tagHandler = $this->createMock(TagHandler::class);
        $tagHandler->expects(self::once())->method('addContentTags')->with([897]);
        $tagHandler->expects(self::once())->method('addTags')->with(['rr897']);

        $controller = new ContentReverseRelations(
            self::createStub(ConfigResolverInterface::class),
            new OutputVisitor([new ContentListVisitor()]),
            $tagHandler,
            25,
        );

        $response = $controller(new Request(), $content, 'related_products', 100, 1);

        self::assertSame('[]', $response->getContent());
    }
}
