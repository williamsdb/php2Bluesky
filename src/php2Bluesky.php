<?php

/**
 * Library to make posting to Bluesky from PHP easier.
 *
 * @author  Neil Thompson <hi@nei.lt>
 * @see     https://php2bluesky.dev
 * @license GNU Lesser General Public License, version 3
 *
 */

namespace williamsdb\php2bluesky;

use cjrasmussen\BlueskyApi\BlueskyApi;
use williamsdb\php2bluesky\BlueskyConsts;
use williamsdb\php2bluesky\php2BlueskyException;
use williamsdb\php2bluesky\RegexPatterns;
use williamsdb\php2bluesky\Version; // Not utilised, for documentation only

/**
 * Class for building array to send to Bluesky API
 */
class php2Bluesky
{

    // what happens when there is no link card image or missing mime type (RANDOM, BLANK, ERROR or URL)
    private string $linkCardFallback;

    // what happens when text is > maxPostSize
    private string $failOverMaxPostSize;

    // a random image to use as a fallback
    private string $randomImageURL;

    // folder to use for temporary files
    private string $fileUploadDir;

    // default language for posts
    private array $defaultLang;

    // whether to auto rotate images
    private bool $autoRotate;

    public function __construct($linkCardFallback = 'BLANK', $failOverMaxPostSize = FALSE, $randomImageURL = 'https://picsum.photos/1024/536', $fileUploadDir = '/tmp', $defaultLang = ['en'], $autoRotate = TRUE)
    {
        $this->linkCardFallback = $linkCardFallback;
        $this->failOverMaxPostSize = $failOverMaxPostSize;
        $this->randomImageURL = $randomImageURL;
        $this->fileUploadDir = $fileUploadDir;
        $this->defaultLang = $defaultLang;
        $this->autoRotate = $autoRotate;
    }

    public function bluesky_connect($handle, $password)
    {
        $connection = new BlueskyApi();
        $connection->auth($handle, $password);
        return $connection;
    }

    private function upload_media_to_bluesky($connection, $filename, $fileUploadDir = '/tmp')
    {

        // helper: fetch remote file with cURL
        $fetchRemote = function ($url) {
            $ch = curl_init($url);
            curl_setopt_array($ch, [
                CURLOPT_FOLLOWLOCATION => true,
                CURLOPT_MAXREDIRS      => 5,
                CURLOPT_RETURNTRANSFER => true,
                CURLOPT_HEADER         => false,
                CURLOPT_SSL_VERIFYPEER => true,
                CURLOPT_USERAGENT => "Mozilla/5.0",
            ]);
            $body = curl_exec($ch);
            $mime = curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
            $err  = curl_error($ch);
            unset($ch);

            if ($body === false) {
                throw new php2BlueskyException("Failed to fetch remote file: " . $err, 1010);
            }

            return [$body, $mime];
        };

        // have we been passed a file?
        if (empty($filename)) return;

        // get mime type and file body
        if (filter_var($filename, FILTER_VALIDATE_URL)) {
            [$body, $mime] = $fetchRemote($filename);
        } else {
            if (!file_exists($filename)) {
                throw new php2BlueskyException("Local file does not exist: " . $filename, 1013);
            }
            $mime = mime_content_type($filename);
            $body = file_get_contents($filename);
        }

        // if we can't determine the mime type, use the fallback
        if (empty($mime) || !is_string($mime)) {
            if (strtoupper($this->linkCardFallback) == 'RANDOM') {
                $filename = $this->randomImageURL;
                [$body, $mime] = $fetchRemote($filename);
            } elseif (strtoupper($this->linkCardFallback) == 'BLANK') {
                if (file_exists(__DIR__ . '/blank.png')) {
                    $filename = __DIR__ . '/blank.png';
                    $mime     = mime_content_type($filename);
                    $body     = file_get_contents($filename);
                } else {
                    throw new php2BlueskyException("BLANK specified for fallback image but blank.png is missing.", 1001);
                }
            } elseif (strtoupper(substr($this->linkCardFallback, 0, 3)) == 'URL') {
                $filename = substr($this->linkCardFallback, 4);
                [$body, $mime] = $fetchRemote($filename);
            } else {
                throw new php2BlueskyException("Could not determine mime type of file.", 1002);
            }
        }

        // truncate mime type at semicolon if present
        if (($pos = strpos($mime, ';')) !== false) {
            $mime = substr($mime, 0, $pos);
        }

        // fix for Amazon s3 downloads sometimes returning incorrect mime type
        if ($mime === 'application/octet-stream' && class_exists('finfo')) {
            $finfo = new \finfo(\FILEINFO_MIME_TYPE);
            $detectedMime = $finfo->buffer($body);

            if ($detectedMime !== false) {
                $mime = $detectedMime;
            }
        }

        // what file type have we got?
        if (!in_array($mime, BlueskyConsts::FILE_TYPES)) {
            throw new php2BlueskyException("File type not supported: " . $mime . " - $filename", 1003);
        }

        // get the size and basename of the file
        $basename = $this->getFileName($filename);
        $size     = strlen($body);

        // is the file image or video?
        if (strpos($mime, 'image') !== false && $mime != "image/gif") {

            // does the image need auto rotating?
            if ($this->autoRotate) {
                $body = $this->rotateImageByExif($body, $filename);
            }

            // does the file size need reducing? (applies to local + remote)
            if ($size > BlueskyConsts::MAX_IMAGE_UPLOAD_SIZE) {
                $newImage = imagecreatefromstring($body);
                if ($newImage === false) {
                    throw new php2BlueskyException("Could not create image resource for resizing.", 1014);
                }

                for ($i = 9; $i >= 1; $i--) {
                    $tempFile = $fileUploadDir . '/' . $basename;
                    imagejpeg($newImage, $tempFile, $i * 10);
                    $size = filesize($tempFile);

                    if ($size < BlueskyConsts::MAX_IMAGE_UPLOAD_SIZE) {
                        $body = file_get_contents($tempFile);
                        unlink($tempFile);
                        break;
                    } else {
                        unlink($tempFile);
                    }
                }
            }

            // upload the file to Bluesky
            $response = $connection->request('POST', 'com.atproto.repo.uploadBlob', [], $body, $mime);
            $image    = $response->blob;

            // get the image dimensions
            $imageInfo = getimagesizefromstring($body);
            if ($imageInfo === false) {
                throw new php2BlueskyException("Could not get the size of the image.", 1004);
            }
        } elseif (strpos($mime, 'video') !== false || $mime == "image/gif") {
            if ($mime == "image/gif") {
                $filename = $this->convertGifToVideo($filename, $this->fileUploadDir);
                $body = file_get_contents($filename);
                $imageInfo = $this->getvideosize($filename);
                unlink($filename);
                $mime = 'video/mp4';
            } else {
                $imageInfo = $this->getvideosize($filename);
            }

            $response  = $connection->request('POST', 'com.atproto.repo.uploadBlob', [], $body, $mime);
            $image     = $response->blob;
        } else {
            throw new php2BlueskyException("File type not supported: " . $mime, 1003);
        }

        // return details for sending to Bluesky
        return [$image, $imageInfo];
    }

    public function post_to_bluesky($connection, $text, $media = '', $link = '', $alt = '', $labels = '', $linkCardFallback = 'UNSET', $lang = '')
    {

        // if set override the default setting for link card fallback for this post
        if ($linkCardFallback != 'UNSET') {
            $this->linkCardFallback = $linkCardFallback;
        }

        // parse for URLs
        $urls = $this->mark_urls($text);
        $text = $this->shorten_links($text, $urls);
        if ($this->failOverMaxPostSize && $this->over_max_post_size($text)) {
            throw new php2BlueskyException(
                "Post text must fit within " . BlueskyConsts::MAX_POST_SIZE . " graphemes and "
                    . BlueskyConsts::MAX_POST_BYTES . " UTF-8 bytes",
                1005
            );
        }

        $links = array();
        $textWithoutLinks = $text;
        if (!empty($urls)) {
            foreach ($urls as $url) {
                $length = $url['end'] - $url['start'];
                $textWithoutLinks = substr_replace($textWithoutLinks, str_repeat(' ', $length), $url['start'], $length);
                $a = [
                    "index" => [
                        "byteStart" => $url['start'],
                        "byteEnd" => $url['end'],
                    ],
                    "features" => [
                        [
                            '$type' => "app.bsky.richtext.facet#link",
                            'uri' => $url['url'],
                        ],
                    ],
                ];

                $links[] = $a;
            }
        }

        // parse for Mentions
        $mentionsData = $this->mark_mentions($connection, $textWithoutLinks);
        $mentions = array();
        if (!empty($mentionsData)) {
            foreach ($mentionsData as $mention) {
                $a = [
                    "index" => [
                        "byteStart" => $mention['start'],
                        "byteEnd" => $mention['end'],
                    ],
                    "features" => [
                        [
                            '$type' => "app.bsky.richtext.facet#mention",
                            'did' => $mention['did'],
                        ],
                    ],
                ];

                $mentions[] = $a;
            }
        }

        // parse for hashtags
        $hashtagData = $this->mark_hashtags($textWithoutLinks);
        $hashtags = array();
        if (!empty($hashtagData)) {
            foreach ($hashtagData as $hashtag) {
                $a = [
                    "index" => [
                        "byteStart" => $hashtag['start'],
                        "byteEnd" => $hashtag['end'],
                    ],
                    "features" => [
                        [
                            '$type' => "app.bsky.richtext.facet#tag",
                            'tag' => $hashtag['hashtag'],
                        ],
                    ],
                ];

                $hashtags[] = $a;
            }
        }

        // now form the arguments for links and mentions
        $facets = array_merge($hashtags, $mentions, $links);
        $facets = [
            'facets' =>
            $facets,
        ];

        // check for labels
        $labelArray = [];

        if (!empty($labels)) {
            // Expect string or array
            $singleLabels = is_array($labels) ? $labels : [$labels];
            foreach ($singleLabels as $label) {
                if (!in_array($label, BlueskyConsts::ALLOWED_LABELS, true)) {
                    throw new php2BlueskyException("Unsupported label: '$label'", 1015);
                }
                $labelArray[] = ['val' => $label];
            }

            // add the labels to the facets
            $label = [
                'labels' => [
                    '$type' => 'com.atproto.label.defs#selfLabels',
                    'values' => $labelArray,
                ],
            ];
        }

        // add any media - will accept multiple images in an array or a single image/video as a string
        $embed = '';

        if (!empty($media)) {

            if (is_array($media)) {

                $k = 0;
                $mediaArray = array();

                // upload each media item until we reach the maximum allowed for a gallery
                while ($k < count($media) && $k < BlueskyConsts::MAX_GALLERY_IMAGES) {

                    $altText = isset($alt[$k]) ? $alt[$k] : '';

                    $result = $this->upload_media_to_bluesky(
                        $connection,
                        $media[$k],
                        $this->fileUploadDir
                    );

                    $response = $result[0];
                    $imageInfo = $result[1];

                    // Can't mix media types - silently ignore video files
                    // when processing an array of media.
                    if (strpos($response->mimeType, 'video') !== false) {
                        $k++;
                        continue;
                    }

                    array_push($mediaArray, [
                        'alt' => $altText,
                        'image' => $response,
                        'aspectRatio' => [
                            'width' => $imageInfo[0],
                            'height' => $imageInfo[1]
                        ]
                    ]);

                    $k++;
                }

                // Gallery items have their own lexicon type.
                foreach ($mediaArray as &$image) {
                    $image['$type'] = 'app.bsky.embed.gallery#image';
                }
                unset($image);

                $embed = [
                    'embed' => [
                        '$type' => 'app.bsky.embed.gallery',
                        'items' => $mediaArray,
                    ],
                ];
            } else {

                $result = $this->upload_media_to_bluesky(
                    $connection,
                    $media,
                    $this->fileUploadDir
                );

                $response = $result[0];
                $imageInfo = $result[1];

                // Check if the media is a video or GIF and build the embed accordingly.
                if (strpos($response->mimeType, 'video') !== false) {

                    $videoEmbed = [
                        '$type' => 'app.bsky.embed.video',
                        'video' => $response
                    ];

                    // Add aspect ratio if we have it.
                    if (!empty($imageInfo)) {
                        $videoEmbed['aspectRatio'] = [
                            'width'  => $imageInfo[0],
                            'height' => $imageInfo[1]
                        ];
                    }

                    $embed = [
                        'embed' => $videoEmbed,
                    ];
                } else {

                    // Has an array been passed for alt text?
                    if (is_array($alt)) {
                        $alt = isset($alt[0]) ? $alt[0] : '';
                    }

                    $mediaArray = [
                        [
                            'alt' => $alt,
                            'image' => $response,
                            'aspectRatio' => [
                                'width' => $imageInfo[0],
                                'height' => $imageInfo[1]
                            ]
                        ]
                    ];

                    // A single image continues to use the standard images embed.
                    $embed = [
                        'embed' => [
                            '$type' => 'app.bsky.embed.images',
                            'images' => $mediaArray,
                        ],
                    ];
                }
            }
        }

        // add any link cards
        if (!empty($link)) {
            $embed = $this->fetch_link_card($connection, $link, $media);
        }

        // if a language has been specified, use it, otherwise use the default
        if (empty($lang)) {
            $lang = $this->defaultLang;
        }

        // build the final arguments
        $args = [
            'collection' => 'app.bsky.feed.post',
            'repo' => $connection->getAccountDid(),
            'record' => [
                'text' => $text,
                'langs' => $lang,
                'createdAt' => date('c'),
                '$type' => 'app.bsky.feed.post',
            ],
        ];
        if (!empty($label)) $embed = array_merge($embed, $label);
        if (!empty($embed)) $args['record'] = array_merge($args['record'], $embed);
        if (!empty($facets)) $args['record'] = array_merge($args['record'], $facets);

        // send to bluesky
        return $connection->request('POST', 'com.atproto.repo.createRecord', $args);
    }

    // add a restriction to a post (e.g. only allow followers to reply)
    public function add_restrictions($connection, $response, $allowList)
    {

        $allowArray = [];

        // check the allow list
        $singleAllows = is_array($allowList) ? $allowList : [$allowList];
        foreach ($singleAllows as $allow) {
            if (!in_array(strtolower($allow), array_map('strtolower', BlueskyConsts::ALLOWED_THREADGATES), true)) {
                throw new php2BlueskyException("Unsupported threadgate: '$allow'", 1023);
            }
            $allowArray[] = ['$type' => 'app.bsky.feed.threadgate#' . strtolower($allow) . 'Rule'];
        }

        // extract the post id
        $parts = explode('/', $response->uri);
        $rkey = end($parts);

        // try adding a restriction
        $args = [
            'repo' => $connection->getAccountDid(),
            'collection' => 'app.bsky.feed.threadgate',
            'rkey' => $rkey,
            'record' => [
                '$type' => 'app.bsky.feed.threadgate',
                'post' => $response->uri,
                'createdAt' => date('c'),
                'allow' => $allowArray
            ]
        ];

        return $connection->request('POST', 'com.atproto.repo.createRecord', $args);
    }

    // take a response from post_to_bluesky and return a permalink
    public function permalink_from_response($response, $handle)
    {

        // Extract the post id
        preg_match('/\/([^\/]+)$/', $response->uri, $matches);

        // Check if a match was found and return it
        if (!empty($matches[1])) {
            return 'https://bsky.app/profile/' . $handle . '/post/' . $matches[1];
        } else {
            throw new php2BlueskyException("No post id found.", 1011);
        }
    }

    public function get_from_bluesky($connection, $link)
    {
        // Extract the account name
        preg_match('/\/([^\/]+)\/([^\/]+)\/([^\/]+)/', $link, $matches);
        $account = isset($matches[3]) ? $matches[3] : '';

        // Extract the post id
        preg_match_all('/\/([^\/]+)/', $link, $matches);
        $postId = isset($matches[1][4]) ? $matches[1][4] : '';

        $args = [
            'repo' => $account,
            'collection' => 'app.bsky.feed.post',
            'rkey' => $postId
        ];

        // retrieve the post from Bluesky using the extracted account name and post id
        return $connection->request('GET', 'com.atproto.repo.getRecord', $args);
    }

    private function mark_mentions($connection, $text)
    {

        $spans = [];
        preg_match_all(RegexPatterns::MENTION_REGEX, $text, $matches, PREG_OFFSET_CAPTURE);

        $mentionsData = array();

        foreach ($matches[1] as $match) {
            $did = $this->get_did_from_handle($connection, substr($match[0], 1));
            if (!empty($did->did)) {

                $mentionsData[] = [
                    "start" => $match[1],
                    "end" => $match[1] + strlen($match[0]),
                    "did" => $did->did,
                ];
            }
        }
        return $mentionsData;
    }

    private function get_did_from_handle($connection, $handle)
    {

        $args = [
            'handle' => $handle,
        ];

        // send to bluesky to get the did for the given handle
        return  $connection->request('GET', 'com.atproto.identity.resolveHandle', $args);
    }

    private function mark_urls($text)
    {
        // First find URLs with protocols
        preg_match_all(RegexPatterns::URL_REGEX, $text, $matches, PREG_OFFSET_CAPTURE);

        $urlData = array();

        foreach ($matches[0] as $match) {
            $url = $match[0];
            $start = $match[1];
            $end = $start + strlen($url);

            $urlData[] = array(
                'start' => $start,
                'end' => $end,
                'url' => $url,
            );
        }

        // Then find URLs without protocols (starting with www. or common TLDs)
        $noProtocolRegex = '/(?<!\S)(www\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?(?:\.[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?)*(?:\/[^\s]*)?|[a-zA-Z0-9](?:[a-zA-Z0-9-]{0,61}[a-zA-Z0-9])?\.(?:com|org|net|edu|gov|mil|int|co|uk|de|fr|jp|au|us|ru|ch|it|nl|se|no|es|mil)(?:\/[^\s]*)?)(?!\S)/i';

        preg_match_all($noProtocolRegex, $text, $noProtocolMatches, PREG_OFFSET_CAPTURE);

        foreach ($noProtocolMatches[0] as $match) {
            $url = $match[0];
            $start = $match[1];
            $end = $start + strlen($url);

            // Check if this URL overlaps with any already found protocol URLs
            $overlap = false;
            foreach ($urlData as $existingUrl) {
                if ($start < $existingUrl['end'] && $end > $existingUrl['start']) {
                    $overlap = true;
                    break;
                }
            }

            if (!$overlap) {
                // Prepend https:// for URLs without protocol
                $fullUrl = 'https://' . $url;

                $urlData[] = array(
                    'start' => $start,
                    'end' => $end,
                    'url' => $fullUrl,
                );
            }
        }

        // Sort by start position to maintain order
        usort($urlData, function ($a, $b) {
            return $a['start'] - $b['start'];
        });

        return $urlData;
    }

    private function mark_hashtags($text)
    {
        // Regex to find hashtags
        preg_match_all(RegexPatterns::TAG_REGEX, $text, $matches, PREG_OFFSET_CAPTURE);

        $hashtagData = array();

        foreach ($matches[0] as $match) {
            $originalHashtag = $match[0]; // Capture the hashtag as it appears in the text
            $start = $match[1];

            // Exclude preceding space or newline (if any) from the start
            if (in_array($originalHashtag[0], [' ', "\n", "\r"])) {
                $start += 1; // Adjust start to exclude the delimiter
                $originalHashtag = substr($originalHashtag, 1);
            }

            // Clean the hashtag (removing trailing punctuation)
            $cleanedHashtag = $this->clean_hashtag($originalHashtag);

            // Calculate the correct end position after cleaning
            $end = $start + strlen($cleanedHashtag);

            $hashtagData[] = array(
                'start' => $start,
                'end' => $end,
                'hashtag' => substr($cleanedHashtag, 1) // Remove the '#' or '＃' prefix
            );
        }

        return $hashtagData;
    }

    private function clean_hashtag($tag)
    {
        // Trim whitespace and remove trailing punctuation
        return preg_replace('/\p{P}+$/u', '', trim($tag));
    }

    private function fetch_link_card($connection, $url, $media = '')
    {

        // The required fields for every embed card
        $card = [
            "uri" => $url,
            "title" => "",
            "description" => "",
            "imageurlff" => $media,
        ];

        $ch = curl_init($url);

        curl_setopt_array($ch, [
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS      => 5,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_HEADER         => false,
            CURLOPT_SSL_VERIFYPEER => true,
            CURLOPT_USERAGENT => "Mozilla/5.0",
        ]);
        $response = curl_exec($ch);
        $err  = curl_error($ch);
        unset($ch);

        if ($response === false) {
            throw new php2BlueskyException("Failed to fetch remote file: " . $err  . " - $url", 1010);
        }

        $html = $response;

        if (false === $html) {
            throw new php2BlueskyException("Error loading url:" . $url, 1006);
        }

        // there are charset issues with HTML5 documents using short charset declaration syntax
        // e.g. <meta charset="..."> instead of <meta http-equiv="Content-Type" content="text/html; charset=...">
        // hence replace the charset declaration to legacy HTML4 before loading everything into DOMDocument
        $html = preg_replace('/<meta[^>]+charset=(.)([a-z0-9-]+)\1[^>]*>/imU', '<meta http-equiv="Content-Type" content="text/html; charset=$2">', $html);

        // Create a new DOMDocument
        $doc = new \DOMDocument();

        // Suppress errors for invalid HTML, if needed
        libxml_use_internal_errors(true);

        // Load the HTML from the string
        $doc->loadHTML($html);

        // Restore error handling
        libxml_use_internal_errors(false);

        // Create a new DOMXPath object for querying the document
        $xpath = new \DOMXPath($doc);

        // Query for "og:title" and "og:description" meta tags
        $title_tag = $xpath->query('//meta[@property="og:title"]/@content');
        if ($title_tag->length > 0) {
            $card["title"] = $title_tag[0]->nodeValue;
        }

        // If there is an "og:description" meta tag, use that as the description
        $description_tag = $xpath->query('//meta[@property="og:description"]/@content');
        if ($description_tag->length > 0) {
            $card["description"] = $description_tag[0]->nodeValue;
        }

        // Check to see if there is a featured image that you can use (assumes WordPress)
        if ($card["imageurlff"] == "") {

            // If there is an "og:image" meta tag, fetch and upload that image
            $image_tag = $xpath->query('//meta[@property="og:image"]/@content')->item(0);

            // Fallback to the WordPress Featured Image class
            if (!$image_tag) {
                $image_tag = $xpath->query('//img[contains(@class, "wp-post-image")]/@src')->item(0);
            }

            // Fallback to the first image in the article body (Last resort)
            if (!$image_tag) {
                $image_tag = $xpath->query('//article//img/@src')->item(0);
            }

            $img_url = $image_tag ? $image_tag->nodeValue : null;

            if (!empty($img_url)) {
                // Naively turn a "relative" URL (just a path) into a full URL, if needed
                if (!parse_url($img_url, PHP_URL_SCHEME)) {
                    $img_url = $url . $img_url;
                }

                // Check to see if this image is a GIF
                if (strtolower(pathinfo($img_url, PATHINFO_EXTENSION)) === 'gif') {
                    // Extract the first frame of the GIF as a static image
                    $img_url = $this->convertGifToImage($img_url, $this->fileUploadDir);
                }

                // Upload the image to Bluesky
                $result = $this->upload_media_to_bluesky($connection, $img_url, $this->fileUploadDir);
                $image = $result[0];
                $imageInfo = $result[1];
            } else {
                if (strtoupper($this->linkCardFallback) == 'RANDOM') {
                    $result = $this->upload_media_to_bluesky($connection, $this->randomImageURL, $this->fileUploadDir);
                    $image = $result[0];
                    $imageInfo = $result[1];
                } elseif (strtoupper($this->linkCardFallback) == 'BLANK') {
                    if (file_exists(__DIR__ . '/blank.png')) {
                        $result = $this->upload_media_to_bluesky($connection, __DIR__ . '/blank.png', $this->fileUploadDir);
                        $image = $result[0];
                        $imageInfo = $result[1];
                    } else {
                        throw new php2BlueskyException("BLANK specified for fallback image but blank.png is missing.", 1001);
                    }
                } elseif (strtoupper(substr($this->linkCardFallback, 0, 3)) == 'URL') {
                    $filename = substr($this->linkCardFallback, 4);
                    $result = $this->upload_media_to_bluesky($connection, $filename, $this->fileUploadDir);
                    $image = $result[0];
                    $imageInfo = $result[1];
                } else {
                    throw new php2BlueskyException("No suitable image found for link card.", 1007);
                }
            }
        } else {
            $img_url = $card["imageurlff"];

            // Check to see if this image is a GIF
            if (strtolower(pathinfo($img_url, PATHINFO_EXTENSION)) === 'gif') {
                // Extract the first frame of the GIF as a static image
                $img_url = $this->convertGifToImage($img_url, $this->fileUploadDir);
            }

            // Upload the image to Bluesky
            $result = $this->upload_media_to_bluesky($connection, $img_url, $this->fileUploadDir);
            $image = $result[0];
            $imageInfo = $result[1];
        }

        $embed = [
            'embed' => [
                '$type' => 'app.bsky.embed.external',
                'external' => [
                    'uri' => $card['uri'],
                    'title' => $card['title'],
                    'description' => $card['description'],
                    'thumb' => $image,
                    'aspectRatio' => [
                        'width' => $imageInfo[0],
                        'height' => $imageInfo[1]
                    ]
                ],
            ],
        ];
        return $embed;
    }

    // get the filename from a URL or local path
    private function getFileName($path)
    {
        // If the path is a URL, use basename to get the filename
        if (filter_var($path, FILTER_VALIDATE_URL)) {
            return basename(parse_url($path, PHP_URL_PATH));
        } else {
            // If the path is a local path, use basename to get the filename
            return basename($path);
        }
    }

    // rotate image based on EXIF orientation
    private function rotateImageByExif($body, $filename)
    {
        $image = imagecreatefromstring($body);
        if ($image === false) return $body;

        $exif = @exif_read_data($filename);
        if (empty($exif['Orientation'])) return $body;

        $rotated = false;
        switch ($exif['Orientation']) {
            case 3:
                $image = imagerotate($image, 180, 0);
                $rotated = true;
                break;
            case 6:
                $image = imagerotate($image, -90, 0);
                $rotated = true;
                break;
            case 8:
                $image = imagerotate($image, 90, 0);
                $rotated = true;
                break;
        }

        if ($rotated) {
            ob_start();
            imagejpeg($image, null, 90);
            $body = ob_get_clean();
            unset($image);
        }

        return $body;
    }

    // get the size of a video file
    private function getvideosize($videoPath)
    {

        $ffprobePath = null;

        // First check local directory
        if (is_file('./ffprobe') && is_executable('./ffprobe')) {
            $ffprobePath = './ffprobe';
        } else {
            // Check OS and look for ffprobe globally
            if (stripos(PHP_OS, 'WIN') === 0) {
                $checkCmd = 'where ffprobe';
            } else {
                $checkCmd = 'command -v ffprobe';
            }

            $ffprobeGlobal = trim(shell_exec($checkCmd) ?? '');

            if ($ffprobeGlobal) {
                // On Windows, 'where' can return multiple paths; take the first one
                $ffprobePath = strtok($ffprobeGlobal, PHP_EOL);
            }
        }

        // If ffprobe is not found in the local directory or globally, throw an exception
        if (!$ffprobePath) {
            throw new php2BlueskyException("FFprobe not found in the local directory or globally.", 1022);
        }

        // Run ffprobe to get JSON output
        $cmd = escapeshellcmd($ffprobePath) . " -v quiet -print_format json -show_streams " . escapeshellarg($videoPath);

        $output = [];
        $returnCode = 0;

        exec($cmd, $output, $returnCode);

        // Check for errors
        if ($returnCode !== 0) {
            throw new php2BlueskyException(
                "FFprobe failed (code $returnCode): " . implode("\n", $output),
                1016
            );
        }

        // Convert output array to string
        $jsonString = implode("\n", $output);
        $json = json_decode($jsonString, true);

        // Validate JSON
        if ($json === null) {
            throw new php2BlueskyException(
                "Failed to parse ffprobe JSON: " . $jsonString,
                1017
            );
        }

        // Extract video stream info
        if (!empty($json['streams'])) {
            foreach ($json['streams'] as $stream) {
                if ($stream['codec_type'] === 'video') {
                    $width = $stream['width'];
                    $height = $stream['height'];

                    $duration = $stream['duration']
                        ?? $json['format']['duration']
                        ?? null;

                    if ($duration === null) {
                        throw new php2BlueskyException("Unable to determine video duration.", 1018);
                    }

                    if ($duration > BlueskyConsts::MAX_VIDEO_DURATION) {
                        throw new php2BlueskyException(
                            "Video duration exceeds maximum allowed duration of " . BlueskyConsts::MAX_VIDEO_DURATION . " seconds.",
                            1009
                        );
                    }

                    return [$width, $height, $duration];
                }
            }
        }
    }

    // convert a GIF to a video file
    private function convertGifToVideo($gifPath, $fileUploadDir = '/tmp')
    {

        // get the path to the ffmpeg executable
        $ffmpegPath = $this->getffmpegPath();

        // get the basename of the file
        $basename = $this->getFileName($gifPath);

        // convert to video
        $newTempFile = $fileUploadDir . '/' . pathinfo($basename, PATHINFO_FILENAME) . '.mp4';
        //        $cmd = escapeshellcmd($ffmpegPath) . " -i " . escapeshellarg($gifPath) . " -y -movflags +faststart -pix_fmt yuv420p " . escapeshellarg($newTempFile) . " 2>&1";
        $cmd = escapeshellcmd($ffmpegPath) .
            " -hide_banner -y" .
            " -i " . escapeshellarg($gifPath) .
            " -vf " . escapeshellarg("scale=trunc(iw/2)*2:trunc(ih/2)*2") .
            " -movflags +faststart" .
            " -pix_fmt yuv420p" .
            " " . escapeshellarg($newTempFile) .
            " 2>&1";
        $output = [];
        $returnCode = 0;

        exec($cmd, $output, $returnCode);

        if ($returnCode !== 0) {
            throw new php2BlueskyException(
                "FFmpeg failed (code $returnCode): " . implode("\n", $output),
                1020
            );
        }

        if (!file_exists($newTempFile) || filesize($newTempFile) === 0) {
            throw new php2BlueskyException(
                "Output file missing or empty. FFmpeg output: " . implode("\n", $output),
                1021
            );
        }

        return $newTempFile;
    }


    // convert a GIF to a image file
    private function convertGifToImage($gifPath, $fileUploadDir = '/tmp')
    {

        // get the path to the ffmpeg executable
        $ffmpegPath = $this->getffmpegPath();

        // convert to image
        $outputFile = tempnam($fileUploadDir, 'gif_frame_') . '.jpg';
        $cmd = sprintf(
            escapeshellarg($ffmpegPath) . ' -hide_banner -y -i %s -frames:v 1 %s 2>&1',
            escapeshellarg($gifPath),
            escapeshellarg($outputFile)
        );

        exec($cmd, $output, $returnCode);

        $output = [];
        $returnCode = 0;

        exec($cmd, $output, $returnCode);

        if ($returnCode !== 0) {
            throw new php2BlueskyException(
                "FFmpeg failed (code $returnCode): " . implode("\n", $output),
                1020
            );
        }

        if (!file_exists($outputFile) || filesize($outputFile) === 0) {
            throw new php2BlueskyException(
                "Output file missing or empty. FFmpeg output: " . implode("\n", $output),
                1021
            );
        }

        return $outputFile;
    }

    // Get the path to the ffmpeg executable, checking both local and global locations
    private function getffmpegPath()
    {

        $ffmpegPath = null;

        // First check local directory
        if (is_file('./ffmpeg') && is_executable('./ffmpeg')) {
            $ffmpegPath = './ffmpeg';
        } else {
            // Check OS and look for ffmpeg globally
            if (stripos(PHP_OS, 'WIN') === 0) {
                $checkCmd = 'where ffmpeg';
            } else {
                $checkCmd = 'command -v ffmpeg';
            }

            $ffmpegGlobal = trim(shell_exec($checkCmd) ?? '');

            if ($ffmpegGlobal) {
                // On Windows, 'where' can return multiple paths; take the first one
                $ffmpegPath = strtok($ffmpegGlobal, PHP_EOL);
            }
        }

        // If ffmpeg is not found in the local directory or globally, throw an exception
        if (!$ffmpegPath) {
            throw new php2BlueskyException("FFmpeg not found in the local directory or globally.", 1019);
        }

        return $ffmpegPath;
    }

    // check if the text is over the max post size
    private function over_max_post_size($text)
    {
        if (strlen($text) > BlueskyConsts::MAX_POST_BYTES) {
            return true;
        }

        $graphemes = function_exists('grapheme_strlen')
            ? grapheme_strlen($text)
            : preg_match_all('/\X/u', $text);
        return !is_int($graphemes) || $graphemes > BlueskyConsts::MAX_POST_SIZE;
    }

    private function shorten_links($text, &$urls)
    {
        $result = '';
        $cursor = 0;
        foreach ($urls as &$url) {
            $result .= substr($text, $cursor, $url['start'] - $cursor);
            $cursor = $url['end'];
            $label = substr($text, $url['start'], $cursor - $url['start']);
            $label = $this->short_link_label($label);
            $url['start'] = strlen($result);
            $result .= $label;
            $url['end'] = strlen($result);
        }
        unset($url);

        return $result . substr($text, $cursor);
    }

    private function short_link_label($label)
    {
        if (!preg_match('~^https?://~i', $label)) {
            return $label;
        }

        $parts = parse_url($label);
        if (empty($parts['host'])) {
            return $label;
        }

        $host = strtolower($parts['host']);
        $defaultPort = strtolower($parts['scheme']) === 'https' ? 443 : 80;
        if (isset($parts['port']) && $parts['port'] !== $defaultPort) {
            $host .= ':' . $parts['port'];
        }

        $path = $parts['path'] ?? '';
        $query = $parts['query'] ?? '';
        $fragment = $parts['fragment'] ?? '';
        $suffix = ($path === '/' ? '' : $path)
            . ($query === '' ? '' : '?' . $query)
            . ($fragment === '' ? '' : '#' . $fragment);

        // Browsers percent-encode non-ASCII bytes when serializing the URL suffix.
        $suffix = preg_replace_callback('/[\x80-\xFF]+/', static function ($match) {
            return rawurlencode($match[0]);
        }, $suffix);

        return $host . (strlen($suffix) > 15 ? substr($suffix, 0, 13) . '...' : $suffix);
    }

    private function extract_url_base($url)
    {
        // Decode the URL first to handle any encoded characters
        $decodedUrl = urldecode($url);

        // Remove "https://" (case-insensitive)
        $decodedUrl = preg_replace('/^https?:\/\//i', '', $decodedUrl);

        // Find the position of the first "?" (query parameters start here)
        $pos = strpos($decodedUrl, "?");

        // Extract the base URL (everything before the "?")
        if ($pos !== false) {
            $baseUrl = substr($decodedUrl, 0, $pos);
        } else {
            // If "?" is not found, take the entire decoded URL
            $baseUrl = $decodedUrl;
        }

        return $baseUrl;
    }

    public function get_rate_limits($connection)
    {

        // Get the response header from the last request
        $responseHeader = $connection->getLastResponseHeader();

        // Split the response header into individual lines
        $lines = explode("\n", $responseHeader);

        // Initialize an array to store the RateLimit fields
        $rateLimit = [];
        foreach ($lines as $line) {
            // Extract RateLimit fields
            if (stripos($line, 'RateLimit-Limit') !== false) {
                $rateLimit['Limit'] = trim(explode(':', $line, 2)[1]);
            } elseif (stripos($line, 'RateLimit-Remaining') !== false) {
                $rateLimit['Remaining'] = trim(explode(':', $line, 2)[1]);
            } elseif (stripos($line, 'RateLimit-Reset') !== false) {
                $rateLimit['Reset'] = trim(explode(':', $line, 2)[1]);
            }
        }

        // Convert RateLimit-Reset to human-readable format
        if (isset($rateLimit['Reset'])) {
            $rateLimit['Reset_Human'] = date('Y-m-d H:i:s', $rateLimit['Reset']);
        }

        return $rateLimit;
    }
}
