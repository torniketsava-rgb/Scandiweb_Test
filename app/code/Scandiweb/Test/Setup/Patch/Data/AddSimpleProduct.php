<?php

declare(strict_types=1);

namespace Scandiweb\Test\Setup\Patch\Data;


use Magento\Catalog\Api\Data\ProductInterface;
use Magento\Catalog\Api\Data\ProductInterfaceFactory;
use Magento\Catalog\Api\ProductRepositoryInterface;
use Magento\Catalog\Model\Product\Attribute\Source\Status;
use Magento\Catalog\Model\Product\Visibility;
use Magento\Catalog\Model\ResourceModel\Category\CollectionFactory as CategoryCollectionFactory;
use Magento\CatalogInventory\Api\StockRegistryInterface;
use Magento\Framework\Exception\LocalizedException;
use Magento\Framework\App\Area;
use Magento\Framework\App\State as AppState;
use Magento\Framework\Setup\Patch\DataPatchInterface;
use Magento\Framework\Setup\Patch\PatchRevertableInterface;
use Magento\Store\Model\StoreManagerInterface;

/**
 * Data patch that creates a simple product and assigns it to the "Men" category if present.
 *
 * The patch is idempotent: if the SKU already exists, it does nothing.
 * The patch is revertable and will remove the created product on revert.
 */
class AddSimpleProduct implements DataPatchInterface, PatchRevertableInterface
{
    /**
     * Repository to retrieve and persist product entities.
     *
     * @var ProductRepositoryInterface
     */
    protected ProductRepositoryInterface $productRepository;

    /**
     * Factory to create product instances.
     *
     * @var ProductInterfaceFactory
     */
    protected ProductInterfaceFactory $productFactory;

    /**
     * Factory for category collections, used to look up the "Men" category.
     *
     * @var CategoryCollectionFactory
     */
    protected CategoryCollectionFactory $categoryCollectionFactory;

    /**
     * Stock registry used to ensure stock state after product save.
     *
     * @var StockRegistryInterface
     */
    protected StockRegistryInterface $stockRegistry;

    /**
     * Store manager to resolve default website/store context.
     *
     * @var StoreManagerInterface
     */
    protected StoreManagerInterface $storeManager;

    /**
     * Application state used to emulate the adminhtml area while creating the product.
     *
     * @var AppState
     */
    protected AppState $appState;

    /**
     * @param ProductRepositoryInterface $productRepository Product repository
     * @param ProductInterfaceFactory    $productFactory Product factory
     * @param CategoryCollectionFactory  $categoryCollectionFactory Category collection factory
     * @param StockRegistryInterface     $stockRegistry Stock registry interface
     * @param StoreManagerInterface      $storeManager Store manager interface
     * @param AppState                   $appState App state for area emulation
     */
    public function __construct(
        ProductRepositoryInterface $productRepository,
        ProductInterfaceFactory $productFactory,
        CategoryCollectionFactory $categoryCollectionFactory,
        StockRegistryInterface $stockRegistry,
        StoreManagerInterface $storeManager,
        AppState $appState
    ) {
        $this->productRepository = $productRepository;
        $this->productFactory = $productFactory;
        $this->categoryCollectionFactory = $categoryCollectionFactory;
        $this->stockRegistry = $stockRegistry;
        $this->storeManager = $storeManager;
        $this->appState = $appState;
    }

    /**
     * Apply the data patch to create the demo simple product and assign it to "Men".
     *
     * @return void
     */
    public function apply(): void
    {

        $this->appState->emulateAreaCode(Area::AREA_ADMINHTML, function () {
            $sku = 'scandiweb-simple-1';

            // Check if product already exists by SKU using product factory helper
            $existingId = (int) $this->productFactory->create()->getIdBySku($sku);
            if ($existingId > 0) {
                return;
            }

            $product = $this->productFactory->create();

            $defaultAttributeSetId = (int) $product->getDefaultAttributeSetId();
            $websiteId = (int) $this->storeManager->getDefaultStoreView()->getWebsiteId();

            $product->setSku($sku);
            $product->setName('Scandiweb Simple Product');
            $product->setTypeId('simple');
            $product->setAttributeSetId($defaultAttributeSetId);
            $product->setPrice(19.99);
            $product->setStatus(Status::STATUS_ENABLED);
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

        // no setup transaction required
    }

    /**
     * {@inheritdoc}
     *
     * @return array<class-string<DataPatchInterface>>
     */
    public static function getDependencies(): array
    {
        return [];
    }

    /**
     * {@inheritdoc}
     *
     * @return string[]
     */
    public function getAliases(): array
    {
        return [];
    }

    /**
     * Revert the data patch by deleting the product with the configured SKU if it exists.
     *
     * @return void
     */
    public function revert(): void
    {
        $sku = 'scandiweb-simple-1';
        try {
            $product = $this->productRepository->get($sku);
            $this->productRepository->delete($product);
        } catch (\Magento\Framework\Exception\NoSuchEntityException $e) {
            // already removed, ignore
        }
        // no setup transaction required
    }

    /**
     * Locate the first active category named "Men" and return its ID.
     *
     * @return int|null Category ID if found; otherwise null
     */
    protected function getMenCategoryId(): ?int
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


