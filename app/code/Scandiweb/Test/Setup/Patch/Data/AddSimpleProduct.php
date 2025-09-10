<?php
declare(strict_types=1);

namespace Scandiweb\Test\Setup\Patch\Data;

use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\App\Area;
use Magento\Framework\App\State as AppState;
use Magento\Framework\Setup\ModuleDataSetupInterface;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\PatchRevertableInterface;
use Magento\Store\Model\StoreManagerInterface;

class AddSimpleProduct implements DataPatchInterface, PatchRevertableInterface
{
    /** @var ModuleDataSetupInterface */
    private $moduleDataSetup;

    /** @var ProductRepositoryInterface */
    private $productRepository;

    /** @var ProductInterfaceFactory */
    private $productFactory;

    /** @var CategoryCollectionFactory */
    private $categoryCollectionFactory;

    /** @var StockRegistryInterface */
    private $stockRegistry;

    /** @var StoreManagerInterface */
    private $storeManager;

    /** @var AppState */
    private $appState;

    public function __construct(
        ModuleDataSetupInterface $moduleDataSetup,
        ProductRepositoryInterface $productRepository,
        ProductInterfaceFactory $productFactory,
        CategoryCollectionFactory $categoryCollectionFactory,
        StockRegistryInterface $stockRegistry,
        StoreManagerInterface $storeManager,
        AppState $appState
    ) {
        $this->moduleDataSetup = $moduleDataSetup;
        $this->productRepository = $productRepository;
        $this->productFactory = $productFactory;
        $this->categoryCollectionFactory = $categoryCollectionFactory;
        $this->stockRegistry = $stockRegistry;
        $this->storeManager = $storeManager;
        $this->appState = $appState;
    }

    public function apply(): void
    {
        $this->moduleDataSetup->getConnection()->startSetup();

        $this->appState->emulateAreaCode(Area::AREA_ADMINHTML, function () {
            $sku = 'scandiweb-simple-1';

            try {
                $this->productRepository->get($sku);
                // Product exists; nothing to do
                return;
            } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
                // continue creating
            }

            $product = $this->productFactory->create();

            $defaultAttributeSetId = (int) $product->getDefaultAttributeSetId();
            $websiteId = (int) $this->storeManager->getDefaultStoreView()->getWebsiteId();

            $product->setSku($sku);
            $product->setName('Scandiweb Simple Product');
            $product->setTypeId('simple');
            $product->setAttributeSetId($defaultAttributeSetId);
            $product->setPrice(19.99);
            $product->setStatus(\Magento\Catalog\Model\Product\Attribute\Source\Status::STATUS_ENABLED);
            $product->setVisibility(Visibility::VISIBILITY_BOTH);
            $product->setWeight(1.0);
            $product->setTaxClassId(0); // None
            $product->setWebsiteIds([$websiteId]);
            $product->setStockData([
                'use_config_manage_stock' => 1,
                'qty' => 100,
                'is_qty_decimal' => 0,
                'is_in_stock' => 1,
            ]);

            // Assign to Men category if found
            $menCategoryId = $this->getMenCategoryId();
            if ($menCategoryId !== null) {
                $product->setCategoryIds([$menCategoryId]);
            }

            try {
                $this->productRepository->save($product);

                // Ensure stock item reflects in-stock state (legacy stock for non-MSI)
                $stockItem = $this->stockRegistry->getStockItemBySku($sku);
                $stockItem->setIsInStock(true);
                $stockItem->setQty(100);
                $this->stockRegistry->updateStockItemBySku($sku, $stockItem);
            } catch (LocalizedException $e) {
                // In setup context, rethrow to fail the patch visibly
                throw $e;
            }
        });

        $this->moduleDataSetup->getConnection()->endSetup();
    }

    public static function getDependencies(): array
    {
        return [];
    }

    public function getAliases(): array
    {
        return [];
    }

    public function revert(): void
    {
        $this->moduleDataSetup->getConnection()->startSetup();
        $sku = 'scandiweb-simple-1';
        try {
            $product = $this->productRepository->get($sku);
            $this->productRepository->delete($product);
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            // already removed, ignore
        }
        $this->moduleDataSetup->getConnection()->endSetup();
    }

    private function getMenCategoryId(): ?int
    {
        $collection = $this->categoryCollectionFactory->create();
        $collection->addAttributeToSelect(['name', 'is_active'])
            ->addAttributeToFilter('name', 'Men')
            ->addAttributeToFilter('is_active', 1)
            ->setPageSize(1);

        $category = $collection->getFirstItem();
        if ($category && $category->getId()) {
            return (int) $category->getId();
        }

        return null;
    }
}


