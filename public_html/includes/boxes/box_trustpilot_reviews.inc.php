<?php
  ////////////////////////////////////////////////////////////////////////////////
  // LiteCart 2.x - Trustpilot Reviews Box (catalog)
  //
  // Displays a random selection of synced Trustpilot reviews on the homepage.
  // Reviews are synced into the database by the job_trustpilot job module
  // (Admin -> Modules -> Job Modules -> Trustpilot Integration).
  ////////////////////////////////////////////////////////////////////////////////

  try {
    $trustpilot_module = new ent_module('job_trustpilot');
  } catch (Throwable $e) {
    return;
  }

  $trustpilot_settings = $trustpilot_module->data['settings'];

  if (empty($trustpilot_settings['status']) || empty($trustpilot_settings['display_status'])) return;

  $min_stars = max(1, min(5, (int)($trustpilot_settings['min_stars'] ?? 3)));
  $num_reviews = max(1, (int)($trustpilot_settings['num_reviews'] ?? 3));
  $trustpilot_url = trim((string)($trustpilot_settings['trustpilot_url'] ?? ''));

  $box_trustpilot_cache_token = cache::token('box_trustpilot_reviews', ['language'], 'file');

  if (cache::capture($box_trustpilot_cache_token)) {

  // Bail silently if reviews have not been synced yet (table does not exist)
    if (database::num_rows(database::query("show tables like '". DB_TABLE_PREFIX ."trustpilot_reviews';"))) {

      $reviews_query = database::query(
        "select * from ". DB_TABLE_PREFIX ."trustpilot_reviews
        where stars >= ". (int)$min_stars ."
        order by rand()
        limit ". (int)$num_reviews ."
        ;"
      );

      if (database::num_rows($reviews_query)) {

        $box_trustpilot_reviews = new ent_view();

        $box_trustpilot_reviews->snippets['reviews'] = [];
        while ($review = database::fetch($reviews_query)) {
          $box_trustpilot_reviews->snippets['reviews'][] = $review;
        }
        $box_trustpilot_reviews->snippets['trustpilot_url'] = $trustpilot_url;

        echo $box_trustpilot_reviews->stitch('views/box_trustpilot_reviews');
      }
    }

    cache::end_capture($box_trustpilot_cache_token);
  }
