<?php
  ////////////////////////////////////////////////////////////////////////////////
  // LiteCart 2.x - Trustpilot Integration (Job Module)
  //
  // Sends a Trustpilot review request email a configurable number of days
  // (default 3) after an order enters the "delivered" order status, and
  // synchronises Trustpilot reviews into the database so they can be
  // displayed on the homepage (see box_trustpilot_reviews).
  ////////////////////////////////////////////////////////////////////////////////

  #[AllowDynamicProperties]
  class job_trustpilot {
    public $id = __CLASS__;
    public $name = 'Trustpilot Integration';
    public $description = 'Sends a Trustpilot review request email after an order has been delivered, and syncs Trustpilot reviews for display on the homepage.';
    public $author = 'Trustpilot Integration';
    public $version = '1.0.0';
    public $website = 'https://www.trustpilot.com';
    public $priority = 0;

  /*--------------------------------------------------------------------------*\
    Hooks (called by ent_module on install / uninstall)
  \*--------------------------------------------------------------------------*/

    public function install() {
      $this->ensure_tables();
    }

    public function uninstall() {
      database::query(
        "drop table if exists ". DB_TABLE_PREFIX ."trustpilot_reviews;"
      );

      database::query(
        "drop table if exists ". DB_TABLE_PREFIX ."trustpilot_requests;"
      );
    }

  /*--------------------------------------------------------------------------*\
    Main job entry point (called by mod_jobs <-> push_jobs cron)
  \*--------------------------------------------------------------------------*/

    public function process($force, $last_run) {

      $this->ensure_tables();

      if (empty($this->settings['status'])) return;

      if (!empty($this->settings['email_status'])) {
        $this->process_review_requests();
      }

      $this->sync_reviews($force);
    }

  /*--------------------------------------------------------------------------*\
    Review request emails
  \*--------------------------------------------------------------------------*/

    private function process_review_requests() {

      $trustpilot_url = trim($this->settings['trustpilot_url'] ?? '');

      if (empty($trustpilot_url)) {
        echo 'Trustpilot URL is not configured - skipping review request emails.'."\n";
        return;
      }

      if (!filter_var($trustpilot_url, FILTER_VALIDATE_URL)) {
        echo 'Trustpilot URL is invalid ('. $trustpilot_url .') - skipping review request emails.'."\n";
        return;
      }

      $delay_days = max(0, (int)($this->settings['email_delay_days'] ?? 3));

      $delivered_status_ids = "(select id from ". DB_TABLE_PREFIX ."order_statuses where state = 'delivered')";

    // Remove tracking rows for orders that are no longer delivered (and have not been emailed yet)
      database::query(
        "delete tr from ". DB_TABLE_PREFIX ."trustpilot_requests tr
        left join ". DB_TABLE_PREFIX ."orders o on (o.id = tr.order_id)
        where tr.date_sent is null
        and (o.id is null or o.order_status_id not in ". $delivered_status_ids .");"
      );

    // Start tracking newly delivered orders.
    // Orders have no "date delivered" column, so the delivery date is recorded
    // the first time the job sees the order in the delivered state (the job
    // runs every 5 minutes, so the error window is negligible for a 3 day delay).
    // The 30 day window on date_updated prevents buyers of long-delivered
    // orders from being emailed when the module is first installed.
      database::query(
        "insert ignore into ". DB_TABLE_PREFIX ."trustpilot_requests (order_id, date_delivered, date_created, date_updated)
        select o.id, now(), now(), now()
        from ". DB_TABLE_PREFIX ."orders o
        where o.order_status_id in ". $delivered_status_ids ."
        and o.date_updated >= date_sub(now(), interval 30 day)
        and not exists (select 1 from ". DB_TABLE_PREFIX ."trustpilot_requests tr where tr.order_id = o.id);"
      );

    // Fetch requests that are due to be sent
      $requests_query = database::query(
        "select tr.order_id,
          o.customer_email, o.customer_firstname, o.customer_lastname, o.language_code
        from ". DB_TABLE_PREFIX ."trustpilot_requests tr
        join ". DB_TABLE_PREFIX ."orders o on (o.id = tr.order_id)
        where tr.date_sent is null
        and tr.date_delivered <= date_sub(now(), interval ". (int)$delay_days ." day)
        and o.order_status_id in ". $delivered_status_ids ."
        and o.customer_email <> ''
        order by tr.date_delivered asc
        limit 50;"
      );

      while ($request = database::fetch($requests_query)) {

        if ($this->send_review_request_email($request, $trustpilot_url)) {

          database::query(
            "update ". DB_TABLE_PREFIX ."trustpilot_requests set
            date_sent = now(),
            date_updated = now()
            where order_id = ". (int)$request['order_id'] ."
            limit 1;"
          );

          echo 'Sent review request for order #'. (int)$request['order_id'] .' to '. $request['customer_email']."\n";

        } else {

          echo 'Failed to send review request for order #'. (int)$request['order_id'] .' to '. $request['customer_email']."\n";
        }
      }
    }

    private function send_review_request_email($order, $trustpilot_url) {

      $language_code = (!empty($order['language_code']) && isset(language::$languages[$order['language_code']])) ? $order['language_code'] : null;

      $aliases = [
        '%store_name' => settings::get('store_name'),
        '%firstname' => $order['customer_firstname'],
        '%lastname' => $order['customer_lastname'],
        '%order_id' => (int)$order['order_id'],
        '%trustpilot_url' => $trustpilot_url,
      ];

      $subject = strtr(
        language::translate(__CLASS__.':email_subject', 'How was your experience with %store_name?', $language_code),
        $aliases
      );

      $text_message = strtr(
        language::translate(__CLASS__.':email_text_message',
          "Hi %firstname,\r\n\r\n"
          ."We hope your recent delivery from %store_name arrived well. Your order #%order_id was delivered a few days ago and we would love to hear how we did.\r\n\r\n"
          ."Would you mind taking a minute to leave us a review on Trustpilot? Your feedback helps other shoppers and helps us to improve.\r\n\r\n"
          ."Leave a review here:\r\n"
          ."%trustpilot_url\r\n\r\n"
          ."Thank you very much for your support!\r\n\r\n"
          ."Best regards,\r\n"
          ."%store_name\r\n",
        $language_code),
        $aliases
      );

      $html_aliases = array_map('functions::escape_html', $aliases);

      $html_message = strtr(
        language::translate(__CLASS__.':email_html_message',
          '<!DOCTYPE html>'."\n"
          .'<html><head><meta charset="utf-8"></head>'."\n"
          .'<body style="margin:0;padding:0;background-color:#f4f4f4;font-family:Arial,Helvetica,sans-serif;">'."\n"
          .'<table role="presentation" width="100%" cellpadding="0" cellspacing="0" style="background-color:#f4f4f4;padding:24px 0;"><tr><td align="center">'."\n"
          .'<table role="presentation" width="600" cellpadding="0" cellspacing="0" style="background-color:#ffffff;border-radius:8px;padding:32px;max-width:600px;"><tr><td>'."\n"
          .'<h1 style="font-size:22px;margin:0 0 16px 0;color:#191919;">How was your experience?</h1>'."\n"
          .'<p style="color:#333333;line-height:1.5;">Hi %firstname,</p>'."\n"
          .'<p style="color:#333333;line-height:1.5;">We hope your order #%order_id from %store_name arrived well. It was delivered a few days ago and we would love to hear how we did.</p>'."\n"
          .'<p style="color:#333333;line-height:1.5;">Would you mind taking a minute to leave us a review on Trustpilot? Your feedback helps other shoppers and helps us to improve.</p>'."\n"
          .'<p style="margin:32px 0;text-align:center;"><a href="%trustpilot_url" target="_blank" style="background-color:#00b67a;color:#ffffff;text-decoration:none;padding:14px 28px;border-radius:4px;font-weight:bold;display:inline-block;">Review us on Trustpilot</a></p>'."\n"
          .'<p style="color:#333333;line-height:1.5;">Thank you very much for your support!</p>'."\n"
          .'<p style="color:#333333;line-height:1.5;">Best regards,<br>%store_name</p>'."\n"
          .'</td></tr></table>'."\n"
          .'</td></tr></table>'."\n"
          .'</body></html>',
        $language_code),
        $html_aliases
      );

      $email = new ent_email();

      try {
        $email->add_recipient($order['customer_email'], trim($order['customer_firstname'] .' '. $order['customer_lastname']))
              ->set_subject($subject)
              ->add_body($text_message)
              ->add_body($html_message, true);
      } catch (Throwable $e) {
        echo 'Could not prepare review request email for order #'. (int)$order['order_id'] .': '. $e->getMessage()."\n";
        return false;
      }

      return $email->send() === true;
    }

  /*--------------------------------------------------------------------------*\
    Trustpilot review synchronisation (Trustpilot API)
  \*--------------------------------------------------------------------------*/

    private function sync_reviews($force) {

      $business_unit_id = trim($this->settings['business_unit_id'] ?? '');
      $api_key = trim($this->settings['api_key'] ?? '');

      if (empty($business_unit_id) || empty($api_key)) return;

    // Sync at most once per hour (unless forced via "Run Now" in the admin area)
      if (empty($force)) {
        $last_query = database::query(
          "select max(date_synced) as last_synced from ". DB_TABLE_PREFIX ."trustpilot_reviews;"
        );
        $last = database::fetch($last_query);
        if (!empty($last['last_synced']) && strtotime($last['last_synced']) > time() - 3600) return;
      }

      $sync_started_at = date('Y-m-d H:i:s');

      $url = 'https://api.trustpilot.com/v1/private/business-units/'. urlencode($business_unit_id)
           . '/reviews?apikey='. urlencode($api_key) .'&perPage=100';

      $reviews = [];

    // Follow pagination (links.next) up to a maximum of 500 reviews
      for ($page = 0; $page < 5 && !empty($url) && count($reviews) < 500; $page++) {

        $response = $this->fetch_url($url);

        if ($response === null) {
          echo "Failed to fetch reviews from the Trustpilot API - keeping previously synced reviews.\n";
          return;
        }

        $data = json_decode($response, true);

        if (!is_array($data) || !isset($data['reviews']) || !is_array($data['reviews'])) {
          echo "Unexpected response from the Trustpilot API - keeping previously synced reviews.\n";
          return;
        }

        $reviews = array_merge($reviews, $data['reviews']);

        $url = $data['links']['next']['href'] ?? null;
      }

      $synced = 0;
      $synced_ids = [];

      foreach ($reviews as $review) {

        if (empty($review['id'])) continue;

        $stars = max(0, min(5, (int)($review['stars'] ?? 0)));
        $created_at = !empty($review['createdAt']) && ($ts = strtotime($review['createdAt'])) ? date('Y-m-d H:i:s', $ts) : null;

        database::query(
          "insert into ". DB_TABLE_PREFIX ."trustpilot_reviews
          (review_id, stars, title, `text`, consumer_name, consumer_country, date_created, date_synced)
          values (
            '". database::input((string)$review['id']) ."',
            ". (int)$stars .",
            '". database::input((string)($review['title'] ?? '')) ."',
            '". database::input((string)($review['text'] ?? '')) ."',
            '". database::input((string)($review['consumer']['displayName'] ?? '')) ."',
            '". database::input((string)($review['consumerCountry'] ?? '')) ."',
            ". ($created_at ? "'". $created_at ."'" : 'null') .",
            '". $sync_started_at ."'
          )
          on duplicate key update
            stars = values(stars),
            title = values(title),
            `text` = values(`text`),
            consumer_name = values(consumer_name),
            consumer_country = values(consumer_country),
            date_created = values(date_created),
            date_synced = values(date_synced);"
        );

        $synced++;
        $synced_ids[] = (string)$review['id'];
      }

    // Remove reviews that are no longer returned by the API
      if (!empty($synced_ids)) {
        database::query(
          "delete from ". DB_TABLE_PREFIX ."trustpilot_reviews
          where review_id not in ('". implode("','", array_map('database::input', $synced_ids)) ."');"
        );
      } else if (empty($reviews)) {
        database::query(
          "delete from ". DB_TABLE_PREFIX ."trustpilot_reviews;"
        );
      }

      if ($synced) {
        echo 'Synced '. $synced .' Trustpilot review(s).'."\n";
      }
    }

    private function fetch_url($url) {

      if (function_exists('curl_init')) {

        $ch = curl_init($url);
        curl_setopt($ch, CURLOPT_RETURNTRANSFER, true);
        curl_setopt($ch, CURLOPT_FOLLOWLOCATION, true);
        curl_setopt($ch, CURLOPT_CONNECTTIMEOUT, 5);
        curl_setopt($ch, CURLOPT_TIMEOUT, 15);
        curl_setopt($ch, CURLOPT_HTTPHEADER, ['Accept: application/json']);
        $response = curl_exec($ch);
        $status = (int)curl_getinfo($ch, CURLINFO_HTTP_CODE);
        $error = curl_error($ch);
        curl_close($ch);

        if ($response === false || $status < 200 || $status >= 300) {
          echo 'Trustpilot API request failed'. ($status ? ' (HTTP '.$status .')' : '') .($error ? ': '. $error : '') ."\n";
          return null;
        }

        return $response;
      }

      $context = stream_context_create([
        'http' => [
          'method' => 'GET',
          'timeout' => 15,
          'ignore_errors' => true,
          'header' => "Accept: application/json\r\n",
        ],
      ]);

      $response = @file_get_contents($url, false, $context);

      return $response !== false ? $response : null;
    }

  /*--------------------------------------------------------------------------*\
    Database tables
  \*--------------------------------------------------------------------------*/

    private function ensure_tables() {

      database::query(
        "create table if not exists ". DB_TABLE_PREFIX ."trustpilot_requests (
          order_id int(11) unsigned not null,
          date_delivered datetime not null,
          date_sent datetime default null,
          date_created datetime not null,
          date_updated datetime not null,
          primary key (order_id),
          key (date_sent),
          key (date_delivered)
        ) engine=MyISAM default charset=utf8mb4;"
      );

      database::query(
        "create table if not exists ". DB_TABLE_PREFIX ."trustpilot_reviews (
          id int(11) unsigned not null auto_increment,
          review_id varchar(64) not null default '',
          stars tinyint(3) unsigned not null default 0,
          title varchar(255) not null default '',
          `text` text,
          consumer_name varchar(128) not null default '',
          consumer_country varchar(2) not null default '',
          date_created datetime default null,
          date_synced datetime not null,
          primary key (id),
          unique key (review_id),
          key (stars),
          key (date_synced)
        ) engine=MyISAM default charset=utf8mb4;"
      );
    }

  /*--------------------------------------------------------------------------*\
    Module settings (Admin -> Modules -> Job Modules -> Trustpilot Integration)
  \*--------------------------------------------------------------------------*/

    function settings() {

      return [
        [
          'key' => 'status',
          'default_value' => '1',
          'title' => language::translate(__CLASS__.':title_status', 'Status'),
          'description' => language::translate(__CLASS__.':description_status', 'Enables or disables the module.'),
          'function' => 'toggle("e/d")',
        ],
        [
          'key' => 'email_status',
          'default_value' => '1',
          'title' => language::translate(__CLASS__.':title_email_status', 'Review Request Emails'),
          'description' => language::translate(__CLASS__.':description_email_status', 'Send customers a Trustpilot review request email after their order has been delivered.'),
          'function' => 'toggle("e/d")',
        ],
        [
          'key' => 'trustpilot_url',
          'default_value' => '',
          'title' => language::translate(__CLASS__.':title_trustpilot_url', 'Trustpilot URL'),
          'description' => language::translate(__CLASS__.':description_trustpilot_url', 'The full URL of your Trustpilot review page, e.g. https://www.trustpilot.com/review/example.com. Review request emails are only sent when this URL is set and valid.'),
          'function' => 'text()',
          'placeholder' => 'https://www.trustpilot.com/review/example.com',
        ],
        [
          'key' => 'email_delay_days',
          'default_value' => '3',
          'title' => language::translate(__CLASS__.':title_email_delay_days', 'Email Delay (Days)'),
          'description' => language::translate(__CLASS__.':description_email_delay_days', 'Number of days after delivery before the review request email is sent.'),
          'function' => 'number()',
        ],
        [
          'key' => 'display_status',
          'default_value' => '1',
          'title' => language::translate(__CLASS__.':title_display_status', 'Homepage Reviews Box'),
          'description' => language::translate(__CLASS__.':description_display_status', 'Display random Trustpilot reviews on the homepage. Requires the Trustpilot API credentials below.'),
          'function' => 'toggle("e/d")',
        ],
        [
          'key' => 'num_reviews',
          'default_value' => '3',
          'title' => language::translate(__CLASS__.':title_num_reviews', 'Number of Reviews'),
          'description' => language::translate(__CLASS__.':description_num_reviews', 'Number of random reviews to display on the homepage.'),
          'function' => 'number()',
        ],
        [
          'key' => 'min_stars',
          'default_value' => '3',
          'title' => language::translate(__CLASS__.':title_min_stars', 'Minimum Star Rating'),
          'description' => language::translate(__CLASS__.':description_min_stars', 'Only reviews with at least this many stars are eligible for display on the homepage.'),
          'function' => 'radio("1","2","3","4","5")',
        ],
        [
          'key' => 'business_unit_id',
          'default_value' => '',
          'title' => language::translate(__CLASS__.':title_business_unit_id', 'Trustpilot Business Unit ID'),
          'description' => language::translate(__CLASS__.':description_business_unit_id', 'Your Trustpilot Business Unit ID, used to sync reviews via the Trustpilot API. Find it in Trustpilot Business under Settings.'),
          'function' => 'text()',
        ],
        [
          'key' => 'api_key',
          'default_value' => '',
          'title' => language::translate(__CLASS__.':title_api_key', 'Trustpilot API Key'),
          'description' => language::translate(__CLASS__.':description_api_key', 'Your Trustpilot API key, used to sync reviews for display on the homepage.'),
          'function' => 'text()',
        ],
        [
          'key' => 'priority',
          'default_value' => '0',
          'title' => language::translate(__CLASS__.':title_priority', 'Priority'),
          'description' => language::translate(__CLASS__.':description_priority', 'Process this module in the given priority order.'),
          'function' => 'number()',
        ],
      ];
    }
  }
