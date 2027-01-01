@extends('app.main')
@section('body')
<div>
    <div>
        <h1 class="h2"><?= $title ?></h1>
        <small class="text-muted">News, notes and guides.</small>
    </div>

    <?php if (count($featured_posts)) : ?>
        <div style="margin-top: 48px;">
            <div class="mb-2">
                <h4>Featured Posts</h4>
            </div>
            <div>
                <div class="row">
                    <?php foreach ($featured_posts as $post) : $author = $post['author']() ?>
                        <div class="col-md-4 col-12 mb-2">
                            <a href="<?= route('blog.show', ['id' => $post['slug']]) ?>" class="card zf-card h-100">
                                <img src="<?= $post['image'] ?>" class="card-img-top" style="aspect-ratio: 16 / 9; object-fit: cover" alt="">
                                <div class="card-body">
                                    <h5 class="card-title text-break"><?= $post['title'] ?></h5>
                                    <small class="text-muted"><?= $author['username'] ?> · <?= \zFramework\Core\Helpers\Date::format($post['created_at'], "F j, Y") ?></small>
                                </div>
                            </a>
                        </div>
                    <?php endforeach ?>
                </div>
            </div>
        </div>
    <?php endif ?>

    <?php if (!count($posts['items']) && !count($featured_posts)) : ?>
        <p class="text-muted mt-5">No posts yet.</p>
    <?php elseif (count($posts['items'])) : ?>
        <div style="margin-top: 48px;">
            <div class="mb-2">
                <h4>Latest Posts</h4>
            </div>
            <div class="row">
                <div class="col-md-8 col-12 mb-2">
                    <?php foreach ($posts['items'] as $post) echo view('Blog.views.client.components.post', compact('post')) ?>
                    <div class="mt-4">
                        <?= $posts['links']() ?>
                    </div>
                </div>
                <div class="col-md-4 col-12">
                    <?= view('Blog.views.client.components.news-letter') ?>
                </div>
            </div>
        </div>
    <?php endif ?>
</div>
@endsection