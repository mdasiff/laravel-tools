<?php

namespace App\Http\Controllers;

use GuzzleHttp\Client;
use Symfony\Component\DomCrawler\Crawler;

class ScraperController extends Controller
{
    public function test()
    {
        $url = 'https://www.99acres.com/2-bhk-bedroom-independent-house-villa-for-sale-in-pratap-nagar-jaipur-500-sq-ft-r1-spid-D60627190'; // replace later

        $client = new Client([
            'headers' => [
                'User-Agent' => 'Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 Chrome/120 Safari/537.36',
                'Accept-Language' => 'en-US,en;q=0.9',
                'Accept' => 'text/html,application/xhtml+xml',
                'Connection' => 'keep-alive',
            ],
        ]);

        $response = $client->get($url);
        $html = $response->getBody()->getContents();

        $crawler = new Crawler($html);

        $data = [];

        $crawler->filter('h1')->each(function ($node) use (&$data) {
            $data[] = $node->text();
        });

        dd($data);
    }
}
