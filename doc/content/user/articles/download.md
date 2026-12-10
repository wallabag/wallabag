---
title: Download
weight: 3
---

You can download each article in several formats: ePUB, MOBI, PDF, XML,
JSON, CSV.

{{< callout type="warning" >}}
MOBI export has been deprecated in 2.5.0 and will be removed in 2.6.0.
{{< /callout >}}

On the article view, click on this icon, in the sidebar:

![download article](/img/user/download_article.png)

You can also download a full category (unread, starred, archive) in
these formats. For example, on **Unread** view, click on this icon in
the top bar:

![download articles](/img/user/download_articles.png)

In ePUB exports, the images of the articles are downloaded and embedded in
the file. Images bigger than 10 MB or 16 megapixels are skipped, and
wallabag stops downloading images after 100 images or 15 seconds. A
download already started when this limit is reached can still take up to
the HTTP timeout.
