<?php

declare(strict_types=1);

namespace Netgen\Bundle\OpenApiIbexaBundle\Tests\Controller;

use Ibexa\Contracts\Core\Repository\Values\Content\ContentInfo as RepositoryContentInfo;
use Ibexa\Contracts\Core\SiteAccess\ConfigResolverInterface;
use Ibexa\Contracts\HttpCache\ResponseTagger\ResponseTagger;
use Ibexa\Core\FieldType\RelationList\Value as RelationListValue;
use Ibexa\HttpCache\Handler\TagHandler;
use Netgen\Bundle\OpenApiIbexaBundle\Controller\ContentRelations;
use Netgen\IbexaSiteApi\API\Values\Content;
use Netgen\IbexaSiteApi\API\Values\ContentInfo;
use Netgen\IbexaSiteApi\API\Values\Field;
use Netgen\IbexaSiteApi\Core\Site\Plugins\FieldType\RelationResolver\Registry;
use Netgen\IbexaSiteApi\Core\Site\Plugins\FieldType\RelationResolver\Resolver\RelationList;
use Netgen\OpenApiIbexa\Page\Output\OutputVisitor;
use Netgen\OpenApiIbexa\Page\Output\Visitor\ContentListVisitor;
use Pagerfanta\Adapter\ArrayAdapter;
use Pagerfanta\Pagerfanta;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpFoundation\Request;

final class ContentRelationsTest extends TestCase
{
    /**
     * Hidden relations are missing from the response, which still has to be purged when they are revealed.
     */
    public function testTagsResponseWithRelationsMissingFromIt(): void
    {
        $tagHandler = $this->createMock(TagHandler::class);
        $tagHandler->expects(self::once())->method('addContentTags')->with([789, 811]);

        $controller = new ContentRelations(
            self::createStub(ConfigResolverInterface::class),
            self::createStub(ResponseTagger::class),
            new OutputVisitor([new ContentListVisitor()]),
            new Registry(['ezobjectrelationlist' => new RelationList()]),
            $tagHandler,
            25,
        );

        $response = $controller(new Request(), $this->createContent(), 'related_items', 100, 1);

        self::assertSame('[]', $response->getContent());
    }

    private function createContent(): Content
    {
        $field = self::createStub(Field::class);
        $field->method('__get')->willReturnMap([
            ['fieldTypeIdentifier', 'ezobjectrelationlist'],
            ['value', new RelationListValue([789, 811])],
        ]);

        $contentInfo = self::createStub(ContentInfo::class);
        $contentInfo->method('__get')->willReturnMap([['innerContentInfo', new RepositoryContentInfo()]]);

        $content = self::createStub(Content::class);
        $content->method('__get')->willReturnMap([['contentInfo', $contentInfo]]);
        $content->method('getLocations')->willReturn([]);
        $content->method('getField')->willReturnMap([['related_items', $field]]);
        $content->method('filterFieldRelations')->willReturn(new Pagerfanta(new ArrayAdapter([])));

        return $content;
    }
}
