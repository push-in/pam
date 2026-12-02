<?php

final class OrderTest extends \Nimbus\Testing\TestCase
{
    public function testShipping(): void
    {
        $fake = $this->fakeBroadcasts();
        $fake->assertNothingBroadcast();
    }
}

final class WithTraitTest extends \Nimbus\Testing\TestCase
{
    use \Nimbus\Testing\FakesBroadcasts;

    public function testShipping(): void
    {
        $this->fakeBroadcasts();
    }
}
?>
-----
<?php

final class OrderTest extends \Nimbus\Testing\TestCase
{
    public function testShipping(): void
    {
        $fake = \Nimbus\Testing\Broadcast::fake();
        $fake->assertNothingBroadcast();
    }
}

final class WithTraitTest extends \Nimbus\Testing\TestCase
{
    use \Nimbus\Testing\FakesBroadcasts;

    public function testShipping(): void
    {
        $this->fakeBroadcasts();
    }
}
?>
