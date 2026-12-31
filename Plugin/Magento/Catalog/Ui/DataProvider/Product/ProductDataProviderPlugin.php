<?php
/**
 * Copyright (C) EC Brands Corporation - All Rights Reserved
 * Contact Licensing@ECInternet.com for use guidelines
 */
declare(strict_types=1);

namespace ECInternet\CatalogFeatures\Plugin\Magento\Catalog\Ui\DataProvider\Product;

use Magento\Catalog\Model\ResourceModel\Product\Collection;
use Magento\Catalog\Ui\DataProvider\Product\ProductDataProvider;
use Magento\Framework\Api\Filter;

/**
 * Plugin for Magento\Catalog\Ui\DataProvider\Product\ProductDataProvider
 *
 * Adds a "Last Purchased Date" column to the admin product grid via a subquery LEFT JOIN
 * on sales_order_item. The join is added lazily and guarded by a flag to prevent duplicates.
 */
class ProductDataProviderPlugin
{
    private const JOIN_ALIAS  = 'ecinternet_lpd';

    private const FIELD_NAME  = 'last_purchased_date';

    /**
     * @var bool
     */
    private $joinAdded = false;

    /**
     * After plugin for getCollection() — adds the last_purchased_date subquery JOIN.
     *
     * @param \Magento\Catalog\Ui\DataProvider\Product\ProductDataProvider  $subject
     * @param \Magento\Catalog\Model\ResourceModel\Product\Collection       $result
     *
     * @return \Magento\Catalog\Model\ResourceModel\Product\Collection
     */
    public function afterGetCollection(ProductDataProvider $subject, $result)
    {
        if (!$result instanceof Collection) {
            return $result;
        }

        $this->addLastPurchasedDateJoin($result);

        return $result;
    }

    /**
     * Around plugin for addOrder() — intercepts last_purchased_date sort and applies it
     * directly against the joined alias column instead of going through addAttributeToSort().
     *
     * @param \Magento\Catalog\Ui\DataProvider\Product\ProductDataProvider $subject
     * @param callable                                                     $proceed
     * @param string                                                       $field
     * @param string                                                       $direction
     *
     * @return void
     */
    public function aroundAddOrder(ProductDataProvider $subject, callable $proceed, $field, $direction): void
    {
        if ($field !== self::FIELD_NAME) {
            $proceed($field, $direction);
            return;
        }

        /** @var Collection $collection */
        $collection = $subject->getCollection();
        if (!$collection instanceof Collection) {
            $proceed($field, $direction);
            return;
        }

        $this->addLastPurchasedDateJoin($collection);

        $collection->getSelect()->order(
            self::JOIN_ALIAS . '.' . self::FIELD_NAME . ' ' . strtoupper($direction)
        );
    }

    /**
     * Around plugin for addFilter() — intercepts the last_purchased_date filter and applies
     * date-range conditions directly against the joined alias column.
     *
     * @param \Magento\Catalog\Ui\DataProvider\Product\ProductDataProvider $subject
     * @param callable                                                      $proceed
     * @param \Magento\Framework\Api\Filter                                $filter
     *
     * @return void
     */
    public function aroundAddFilter(ProductDataProvider $subject, callable $proceed, Filter $filter): void
    {
        if ($filter->getField() !== self::FIELD_NAME) {
            $proceed($filter);
            return;
        }

        /** @var Collection $collection */
        $collection = $subject->getCollection();
        if (!$collection instanceof Collection) {
            $proceed($filter);
            return;
        }

        $this->addLastPurchasedDateJoin($collection);

        $column = self::JOIN_ALIAS . '.' . self::FIELD_NAME;
        $conditionValue = $filter->getValue();

        if (is_array($conditionValue)) {
            if (!empty($conditionValue['from'])) {
                $collection->getSelect()->where($column . ' >= ?', $conditionValue['from']);
            }
            if (!empty($conditionValue['to'])) {
                $collection->getSelect()->where($column . ' <= ?', $conditionValue['to']);
            }
        } else {
            $collection->getSelect()->where($column . ' = ?', $conditionValue);
        }
    }

    /**
     * Add the last_purchased_date subquery LEFT JOIN to the collection select, once only.
     *
     * @param \Magento\Catalog\Model\ResourceModel\Product\Collection $collection
     *
     * @return void
     */
    private function addLastPurchasedDateJoin(Collection $collection): void
    {
        if ($this->joinAdded) {
            return;
        }

        $connection = $collection->getConnection();
        $orderItemTable = $collection->getTable('sales_order_item');

        $subquery = $connection->select()
            ->from($orderItemTable, ['product_id', 'last_purchased_date' => 'MAX(created_at)'])
            ->group('product_id');

        $collection->getSelect()->joinLeft(
            [self::JOIN_ALIAS => $subquery],
            sprintf('%s.product_id = e.entity_id', self::JOIN_ALIAS),
            [self::FIELD_NAME => self::JOIN_ALIAS . '.' . self::FIELD_NAME]
        );

        $this->joinAdded = true;
    }
}
