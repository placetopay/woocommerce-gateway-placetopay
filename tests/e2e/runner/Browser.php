<?php

namespace E2E;

/**
 * The buyer in a real browser (tests/e2e/browser/buyer.js). One browser stays open for the whole run:
 * the buyer logs in once and every scenario continues in the same window.
 */
class Browser
{
    /**
     * @var resource
     */
    private $process;

    /**
     * @var resource[]
     */
    private $pipes;

    /**
     * @var string
     */
    private $screenshotsDir;

    /**
     * @var array<string, array{number: string, expiration: string, cvv: string}>
     */
    private $cards;

    public function __construct(string $storeUrl, string $screenshotsDir, array $cards, bool $headed)
    {
        $this->screenshotsDir = $screenshotsDir;
        $this->cards = $cards;

        $command = 'node ' . escapeshellarg(dirname(__DIR__) . '/browser/buyer.js')
            . ' ' . escapeshellarg("--store={$storeUrl}")
            . ' ' . escapeshellarg('--login=' . Store::CUSTOMER_LOGIN)
            . ' ' . escapeshellarg('--password=' . Store::CUSTOMER_PASSWORD)
            . ($headed ? ' --headed' : '');

        $this->process = proc_open($command, [['pipe', 'r'], ['pipe', 'w'], STDERR], $this->pipes);

        if (!is_resource($this->process)) {
            throw new \RuntimeException('The browser could not be started');
        }
    }

    public function close(): void
    {
        if (is_resource($this->process)) {
            fwrite($this->pipes[0], json_encode(['command' => 'close']) . "\n");
            fclose($this->pipes[0]);
            fclose($this->pipes[1]);
            proc_close($this->process);
        }
    }

    /**
     * Fills the checkout form, selects the gateway and places the order.
     *
     * @return array{methods?: string[], orderId?: int, processUrl?: string, notices?: string[]}
     */
    public function checkout(string $checkoutUrl, ?int $productId, string $gatewayId, array $billing, string $screenshot): array
    {
        return $this->send([
            'command' => 'checkout',
            'checkout' => $checkoutUrl,
            'product' => $productId,
            'gateway' => $gatewayId,
            'billing' => $billing,
        ], $screenshot);
    }

    /**
     * @param string $card approved, rejected or pending (see tests/e2e/cards.json).
     * @return array{storeRedirect?: string, notices?: string[], orderPage?: array|null, finalUrl: string}
     */
    public function pay(string $processUrl, string $card, string $screenshot, array $options = []): array
    {
        if (empty($this->cards[$card]['number'])) {
            throw new SkipScenario("No {$card} card in tests/e2e/cards.json");
        }

        return $this->send(array_merge([
            'command' => 'pay',
            'url' => $processUrl,
            'card' => $this->cards[$card]['number'],
            'expiration' => $this->cards[$card]['expiration'],
            'cvv' => $this->cards[$card]['cvv'],
        ], $options), $screenshot);
    }

    public function cancel(string $processUrl, string $screenshot): array
    {
        return $this->send(['command' => 'pay', 'url' => $processUrl, 'cancel' => true], $screenshot);
    }

    /**
     * Each scenario starts with a new WooCommerce session: empty cart and no notices of the previous one.
     */
    public function resetSession(): void
    {
        $this->send(['command' => 'reset'], null);
    }

    /**
     * A Store API cart update of the buyer while paying, as another checkout tab would send.
     */
    public function cartUpdate(): int
    {
        return (int) ($this->send(['command' => 'cartUpdate'], null)['status'] ?? 0);
    }

    /**
     * The Store API checkout read of the buyer while paying, as opening the checkout page in another tab does.
     */
    public function checkoutRefresh(): int
    {
        return (int) ($this->send(['command' => 'checkoutRefresh'], null)['status'] ?? 0);
    }

    public function cartItems(): int
    {
        return array_sum(array_column($this->send(['command' => 'cart'], null)['items'] ?? [], 'quantity'));
    }

    private function send(array $command, ?string $screenshot): array
    {
        if ($screenshot !== null) {
            $command['screenshot'] = "{$this->screenshotsDir}/{$screenshot}";
        }

        fwrite($this->pipes[0], json_encode($command) . "\n");
        $line = fgets($this->pipes[1]);
        $result = json_decode((string) $line, true);

        if (!is_array($result)) {
            throw new \RuntimeException("Browser {$command['command']} did not answer: {$line}");
        }

        if (!empty($result['error'])) {
            throw new \RuntimeException("Browser {$command['command']}: {$result['error']}"
                . (isset($result['screenshot']) ? " (screenshot {$result['screenshot']})" : ''));
        }

        return $result;
    }
}

class SkipScenario extends \RuntimeException
{
}
