<?php

namespace Tests\Feature;

use App\Services\GradingSqsConfiguration;
use Illuminate\Queue\SqsQueue;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Tests\TestCase;

class SqsDeadLetterIntegrationTest extends TestCase
{
    public function test_transport_delivery_exhaustion_moves_message_to_the_configured_dead_letter_queue(): void
    {
        if (env('RUN_SQS_INTEGRATION_TESTS') !== '1') {
            $this->markTestSkipped('Run with RUN_SQS_INTEGRATION_TESTS=1 against isolated ElasticMQ.');
        }

        app(GradingSqsConfiguration::class)->assertSafe();
        $queue = Queue::connection('grading_sqs');
        $this->assertInstanceOf(SqsQueue::class, $queue);
        $client = $queue->getSqs();
        $suffix = Str::lower(Str::random(10));
        $sourceUrl = $client->createQueue(['QueueName' => 'grading-test-'.$suffix])['QueueUrl'];
        $deadUrl = $client->createQueue(['QueueName' => 'grading-test-dlq-'.$suffix])['QueueUrl'];
        $deadArn = $client->getQueueAttributes([
            'QueueUrl' => $deadUrl,
            'AttributeNames' => ['QueueArn'],
        ])['Attributes']['QueueArn'];
        $client->setQueueAttributes([
            'QueueUrl' => $sourceUrl,
            'Attributes' => [
                'VisibilityTimeout' => '0',
                'ReceiveMessageWaitTimeSeconds' => '0',
                'MessageRetentionPeriod' => '600',
                'RedrivePolicy' => json_encode([
                    'deadLetterTargetArn' => $deadArn,
                    'maxReceiveCount' => '2',
                ], JSON_THROW_ON_ERROR),
            ],
        ]);
        $client->sendMessage(['QueueUrl' => $sourceUrl, 'MessageBody' => 'minimal-test-message']);

        try {
            $deadLetterMessage = null;
            for ($attempt = 0; $attempt < 6 && $deadLetterMessage === null; $attempt++) {
                $response = $client->receiveMessage([
                    'QueueUrl' => $sourceUrl,
                    'WaitTimeSeconds' => 0,
                    'AttributeNames' => ['ApproximateReceiveCount'],
                ]);
                if (isset($response['Messages'][0])) {
                    $client->changeMessageVisibility([
                        'QueueUrl' => $sourceUrl,
                        'ReceiptHandle' => $response['Messages'][0]['ReceiptHandle'],
                        'VisibilityTimeout' => 0,
                    ]);
                }

                $deadResponse = $client->receiveMessage([
                    'QueueUrl' => $deadUrl,
                    'WaitTimeSeconds' => 0,
                ]);
                $deadLetterMessage = $deadResponse['Messages'][0] ?? null;
            }

            $this->assertNotNull($deadLetterMessage, 'The SQS redrive policy did not move the message to its DLQ.');
            $this->assertSame('minimal-test-message', $deadLetterMessage['Body']);
        } finally {
            $client->deleteQueue(['QueueUrl' => $sourceUrl]);
            $client->deleteQueue(['QueueUrl' => $deadUrl]);
        }
    }
}
