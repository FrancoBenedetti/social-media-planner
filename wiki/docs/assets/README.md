# Documentation Assets (Images, Screenshots & Videos)

Store screenshots, diagrams, and video files here to enrich your documentation.

### Supported Media Types:
- **Images & Screenshots:** `.png`, `.jpg`, `.jpeg`, `.webp`, `.svg`, `.gif`
- **Video Screencasts & Demos:** `.mp4`, `.webm`, `.ogg`, `.ogv`, `.mov`

### Usage in Markdown:
- **Screenshot / Diagram:** `![UI Overview](assets/images/overview.png)`
- **Video Player (Auto-Embedded):** `[Video Walkthrough](assets/videos/demo.mp4)` or `![Demo](assets/videos/demo.mp4)`
- **External Video:** Place standalone YouTube, Vimeo, or Loom URLs on their own line.

When running `qwiki-builder publish`, local asset references are automatically uploaded to Standalone Qwiki via the headless REST API and rewritten to remote URLs.
