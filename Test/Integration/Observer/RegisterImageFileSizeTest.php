<?php

declare(strict_types=1);

namespace MageSuite\LazyResize\Test\Integration\Observer;

#[\Magento\TestFramework\Fixture\AppIsolation(true)]
#[\Magento\TestFramework\Fixture\DbIsolation(true)]
class RegisterImageFileSizeTest extends \PHPUnit\Framework\TestCase
{
    protected const string EVENT_NAME = 'google_structured_data_product_image_url_before';
    protected const string IMAGE_FILE = '/m/a/magento_image.jpg';
    protected const int KNOWN_FILE_SIZE = 1234;
    protected const int EVENT_FILE_SIZE = 4321;

    protected ?\Magento\TestFramework\ObjectManager $objectManager;
    protected ?\Magento\Framework\Event\ManagerInterface $eventManager;
    protected ?\MageSuite\LazyResize\Api\FileSizeRepositoryInterface $fileSizeRepository;

    protected function setUp(): void
    {
        $this->objectManager = \Magento\TestFramework\ObjectManager::getInstance();
        $this->eventManager = $this->objectManager->get(\Magento\Framework\Event\ManagerInterface::class);
        $this->fileSizeRepository = $this->objectManager->get(\MageSuite\LazyResize\Api\FileSizeRepositoryInterface::class);
    }

    public function testRegistersFileSizeOfImageNotInGallery(): void
    {
        $this->eventManager->dispatch(self::EVENT_NAME, ['file' => '/n/o/not_in_gallery.jpg', 'file_size' => self::EVENT_FILE_SIZE]);

        $this->assertSame(self::EVENT_FILE_SIZE, $this->fileSizeRepository->getFileSize('/n/o/not_in_gallery.jpg'));
    }

    public function testIgnoresMissingFileSizeSoKnownFileSizeIsKept(): void
    {
        $this->fileSizeRepository->addFileSize(self::IMAGE_FILE, self::KNOWN_FILE_SIZE);

        $this->eventManager->dispatch(self::EVENT_NAME, ['file' => self::IMAGE_FILE, 'file_size' => 0]);

        $this->assertSame(self::KNOWN_FILE_SIZE, $this->fileSizeRepository->getFileSize(self::IMAGE_FILE));
    }
}
