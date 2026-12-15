<section id="box-trustpilot-reviews" class="card">

  <div class="card-header">
    <h2 class="card-title"><?php echo language::translate('job_trustpilot:title_box', 'Customer Reviews'); ?></h2>
  </div>

  <div class="card-body">
    <div class="trustpilot-reviews">
      <?php foreach ($reviews as $review) { ?>
      <article class="trustpilot-review">
        <div class="trustpilot-stars" role="img" aria-label="<?php echo (int)$review['stars']; ?> <?php echo language::translate('job_trustpilot:title_stars_out_of_5', 'out of 5 stars'); ?>">
          <?php for ($i = 1; $i <= 5; $i++) { ?><span class="star<?php echo $i <= (int)$review['stars'] ? ' filled' : ''; ?>"><?php echo $i <= (int)$review['stars'] ? '&#9733;' : '&#9734;'; ?></span><?php } ?>
        </div>
        <?php if (!empty($review['title'])) { ?>
        <h3 class="trustpilot-title"><?php echo functions::escape_html($review['title']); ?></h3>
        <?php } ?>
        <p class="trustpilot-text"><?php echo functions::escape_html($review['text']); ?></p>
        <footer class="trustpilot-meta">
          <span class="trustpilot-consumer"><?php echo functions::escape_html($review['consumer_name']); ?></span>
          <?php if (!empty($review['date_created'])) { ?>
          <time datetime="<?php echo functions::escape_html(date('c', strtotime($review['date_created']))); ?>"><?php echo functions::escape_html(date('j M Y', strtotime($review['date_created']))); ?></time>
          <?php } ?>
        </footer>
      </article>
      <?php } ?>
    </div>

    <?php if (!empty($trustpilot_url)) { ?>
    <p class="trustpilot-more"><a href="<?php echo functions::escape_html($trustpilot_url); ?>" target="_blank" rel="noopener"><?php echo language::translate('job_trustpilot:title_read_more', 'Read more reviews on Trustpilot'); ?></a></p>
    <?php } ?>
  </div>

</section>

<style>
#box-trustpilot-reviews .trustpilot-reviews {
  display: grid;
  grid-template-columns: repeat(auto-fit, minmax(260px, 1fr));
  gap: 1.5em;
}
#box-trustpilot-reviews .trustpilot-review {
  border: 1px solid #e6e6e6;
  border-radius: 6px;
  padding: 1em 1.25em;
  background: #fff;
}
#box-trustpilot-reviews .trustpilot-stars {
  font-size: 1.35em;
  line-height: 1;
  margin-bottom: 0.5em;
  letter-spacing: 0.08em;
}
#box-trustpilot-reviews .trustpilot-stars .star { color: #dcdce6; }
#box-trustpilot-reviews .trustpilot-stars .star.filled { color: #00b67a; }
#box-trustpilot-reviews .trustpilot-title {
  font-size: 1.05em;
  margin: 0 0 0.4em 0;
}
#box-trustpilot-reviews .trustpilot-text {
  margin: 0 0 0.8em 0;
  color: #444;
}
#box-trustpilot-reviews .trustpilot-meta {
  font-size: 0.85em;
  color: #888;
  display: flex;
  justify-content: space-between;
  gap: 1em;
}
#box-trustpilot-reviews .trustpilot-consumer { font-weight: bold; color: #555; }
#box-trustpilot-reviews .trustpilot-more {
  margin-top: 1.25em;
  text-align: right;
}
</style>
