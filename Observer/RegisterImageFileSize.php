<?php

declare(strict_types=1);

namespace MageSuite\LazyResize\Observer;

class RegisterImageFileSize implements \Magento\Framework\Event\ObserverInterface
{
    public function __construct(
        protected \MageSuite\LazyResize\Api\FileSizeRepositoryInterface $fileSizeRepository
    ) {
    }

    public function execute(\Magento\Framework\Event\Observer $observer): void
    {
        $file = (string) $observer->getData('file');
        $fileSize = (int) $observer->getData('file_size');

        if ($file === '' || $fileSize <= 0) {
            return;
        }

        $this->fileSizeRepository->addFileSize($file, $fileSize);
    }
}
