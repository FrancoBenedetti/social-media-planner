import { api } from './api.js';

const analyticsState = {
    workspaceId: null,
    days: 30,
    platform: 'all',
    data: null,
    syncing: false,
    sortBy: 'interactions',
};

function escapeHtml(value) {
    return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
}

function formatNumber(n) {
    return Number(n || 0).toLocaleString();
}

function formatPlatformLabel(platform) {
    const map = {
        all: 'Summary',
        instagram: 'Instagram',
        facebook: 'Facebook',
        linkedin: 'LinkedIn',
        tiktok: 'TikTok',
        youtube: 'YouTube',
        x: 'X',
        pinterest: 'Pinterest',
        threads: 'Threads',
    };
    return map[platform] || platform;
}

function buildLineChartSvg(series, valueKey, color = '#6366f1') {
    if (!Array.isArray(series) || series.length === 0) {
        return '<div class="analytics-empty">No time-series data in this range.</div>';
    }

    const width = 680;
    const height = 170;
    const padLeft = 42;
    const padRight = 14;
    const padTop = 14;
    const padBottom = 26;
    const plotW = width - padLeft - padRight;
    const plotH = height - padTop - padBottom;

    const values = series.map((pt) => Number(pt[valueKey] || 0));
    const maxVal = Math.max(...values, 1);
    const minVal = 0;

    const coords = series.map((pt, idx) => {
        const x = series.length === 1
            ? padLeft + plotW / 2
            : padLeft + (idx / (series.length - 1)) * plotW;
        const val = Number(pt[valueKey] || 0);
        const y = padTop + plotH - ((val - minVal) / (maxVal - minVal)) * plotH;
        return { x, y, val, date: pt.date };
    });

    const polylinePoints = coords.map((c) => `${c.x.toFixed(1)},${c.y.toFixed(1)}`).join(' ');
    const areaPoints = `${coords[0].x.toFixed(1)},${(padTop + plotH).toFixed(1)} ${polylinePoints} ${coords[coords.length - 1].x.toFixed(1)},${(padTop + plotH).toFixed(1)}`;

    const gridLines = [0, 0.5, 1].map((ratio) => {
        const y = padTop + plotH - ratio * plotH;
        const label = Math.round(maxVal * ratio);
        return `
            <line x1="${padLeft}" y1="${y.toFixed(1)}" x2="${width - padRight}" y2="${y.toFixed(1)}" stroke="var(--grid-line)" stroke-dasharray="3,3" />
            <text x="${padLeft - 6}" y="${(y + 4).toFixed(1)}" text-anchor="end" font-size="10" fill="var(--muted)">${formatNumber(label)}</text>
        `;
    }).join('');

    const step = Math.max(1, Math.floor(series.length / 6));
    const xLabels = coords
        .filter((_, i) => i === 0 || i === coords.length - 1 || i % step === 0)
        .map((c) => `<text x="${c.x.toFixed(1)}" y="${height - 6}" text-anchor="middle" font-size="10" fill="var(--muted)">${escapeHtml(c.date.slice(5))}</text>`)
        .join('');

    const dots = coords.map((c) => `
        <circle cx="${c.x.toFixed(1)}" cy="${c.y.toFixed(1)}" r="3.2" fill="${color}" stroke="var(--surface)" stroke-width="1.5">
            <title>${escapeHtml(c.date)}: ${formatNumber(c.val)}</title>
        </circle>
    `).join('');

    const gradId = `grad-${valueKey}`;
    return `
        <svg viewBox="0 0 ${width} ${height}" class="analytics-svg" role="img" aria-label="${escapeHtml(valueKey)} trend chart">
            <defs>
                <linearGradient id="${gradId}" x1="0" y1="0" x2="0" y2="1">
                    <stop offset="0%" stop-color="${color}" stop-opacity="0.22" />
                    <stop offset="100%" stop-color="${color}" stop-opacity="0.01" />
                </linearGradient>
            </defs>
            ${gridLines}
            <polygon points="${areaPoints}" fill="url(#${gradId})" />
            <polyline fill="none" stroke="${color}" stroke-width="2.2" points="${polylinePoints}" />
            ${dots}
            ${xLabels}
        </svg>
    `;
}

function renderBreakdownBadges(breakdown, metricKey) {
    if (!Array.isArray(breakdown) || breakdown.length === 0) {
        return '<div class="metric-breakdown-pill"><span>No connected data</span><strong>0</strong></div>';
    }
    return breakdown.map((item) => `
        <div class="metric-breakdown-pill">
            <span>${escapeHtml(formatPlatformLabel(item.platform))}</span>
            <strong>${formatNumber(item[metricKey] || 0)}</strong>
        </div>
    `).join('');
}

function renderMetricCard({ title, total, subtitle, series, valueKey, breakdown, color }) {
    return `
        <article class="metric-card">
            <div class="metric-card__layout">
                <div class="metric-card__main">
                    <div class="metric-card__header">
                        <div class="metric-card__kpi">
                            <span class="metric-card__label">${escapeHtml(title)}</span>
                            <strong class="metric-card__value">${formatNumber(total)}</strong>
                            ${subtitle ? `<span class="metric-card__sub">${escapeHtml(subtitle)}</span>` : ''}
                        </div>
                    </div>
                    <div class="metric-card__chart">
                        ${buildLineChartSvg(series, valueKey, color)}
                    </div>
                </div>
                <aside class="metric-card__breakdown">
                    ${renderBreakdownBadges(breakdown, valueKey)}
                </aside>
            </div>
        </article>
    `;
}

function renderAnalyticsView(container) {
    const data = analyticsState.data;
    if (!data) {
        container.innerHTML = '<div class="analytics-empty">Loading analytics...</div>';
        return;
    }

    const { summary, platform_breakdown: breakdown, time_series: series, top_posts: topPosts, internal_health: health } = data;
    const platforms = ['all', 'instagram', 'facebook', 'linkedin'];

    const sortedPosts = [...(topPosts || [])].sort((a, b) => {
        if (analyticsState.sortBy === 'published_at') {
            return String(b.published_at || '').localeCompare(String(a.published_at || ''));
        }
        return Number(b[analyticsState.sortBy] || 0) - Number(a[analyticsState.sortBy] || 0);
    });

    const deltaSign = summary.followers_delta > 0 ? '+' : '';
    const followersSub = `${deltaSign}${formatNumber(summary.followers_delta)} in period`;
    const engagementSub = `${summary.engagement_rate}% engagement rate`;
    const csvUrl = api.getAnalyticsCsvUrl(analyticsState.workspaceId, analyticsState.days, analyticsState.platform);
    const byStatus = health?.by_status || {};

    container.innerHTML = `
        <div class="analytics-toolbar">
            <div class="analytics-platform-tabs" role="tablist" aria-label="Platform Filter">
                ${platforms.map((p) => `
                    <button type="button" class="btn btn--ghost ${analyticsState.platform === p ? 'is-active' : ''}" data-analytics-platform="${p}">
                        ${escapeHtml(formatPlatformLabel(p))}
                    </button>
                `).join('')}
            </div>
            <div class="analytics-controls">
                <select id="analytics-days-select" aria-label="Date range">
                    <option value="7" ${analyticsState.days === 7 ? 'selected' : ''}>Last 7 days</option>
                    <option value="30" ${analyticsState.days === 30 ? 'selected' : ''}>Last 30 days</option>
                    <option value="90" ${analyticsState.days === 90 ? 'selected' : ''}>Last 90 days</option>
                </select>
                <a class="btn btn--ghost" href="${escapeHtml(csvUrl)}">Export CSV</a>
                <button type="button" id="analytics-sync-btn" class="btn btn--primary" ${analyticsState.syncing ? 'disabled' : ''}>
                    ${analyticsState.syncing ? 'Syncing...' : 'Sync Now'}
                </button>
            </div>
        </div>

        <h2 class="analytics-section-title">Account</h2>
        <div class="analytics-cards">
            ${renderMetricCard({
                title: 'Followers',
                total: summary.followers,
                subtitle: followersSub,
                series,
                valueKey: 'followers',
                breakdown,
                color: '#6366f1',
            })}
            ${renderMetricCard({
                title: 'Impressions',
                total: summary.impressions,
                subtitle: `${formatNumber(summary.reach)} reach`,
                series,
                valueKey: 'impressions',
                breakdown,
                color: '#0ea5e9',
            })}
        </div>

        <h2 class="analytics-section-title">Posts (${formatNumber(summary.posts_published)} published)</h2>
        <div class="analytics-cards">
            ${renderMetricCard({
                title: 'Interactions',
                total: summary.interactions,
                subtitle: engagementSub,
                series,
                valueKey: 'interactions',
                breakdown,
                color: '#10b981',
            })}
        </div>

        <article class="metric-card">
            <div class="analytics-table-header">
                <h3>Post Performance</h3>
                <label class="analytics-sort-label">
                    Sort by
                    <select id="analytics-sort-select">
                        <option value="interactions" ${analyticsState.sortBy === 'interactions' ? 'selected' : ''}>Interactions</option>
                        <option value="impressions" ${analyticsState.sortBy === 'impressions' ? 'selected' : ''}>Impressions</option>
                        <option value="reach" ${analyticsState.sortBy === 'reach' ? 'selected' : ''}>Reach</option>
                        <option value="published_at" ${analyticsState.sortBy === 'published_at' ? 'selected' : ''}>Newest</option>
                    </select>
                </label>
            </div>
            ${sortedPosts.length === 0 ? '<div class="analytics-empty">No published posts in this date range yet.</div>' : `
                <div class="analytics-table-wrap">
                    <table class="analytics-table">
                        <thead>
                            <tr>
                                <th>Post</th>
                                <th>Platform</th>
                                <th>Format</th>
                                <th>Published</th>
                                <th>Impressions</th>
                                <th>Reach</th>
                                <th>Interactions</th>
                                <th>Eng. Rate</th>
                            </tr>
                        </thead>
                        <tbody>
                            ${sortedPosts.map((post) => `
                                <tr>
                                    <td class="analytics-post-cell">
                                        ${post.thumbnail_url ? `<img src="${escapeHtml(post.thumbnail_url)}" alt="" class="analytics-post-thumb">` : ''}
                                        <div>
                                            <strong>${escapeHtml(post.title || 'Untitled Post')}</strong>
                                            <div class="analytics-post-caption">${escapeHtml(post.caption || '')}</div>
                                        </div>
                                    </td>
                                    <td><span class="badge">${escapeHtml(formatPlatformLabel(post.platform))}</span></td>
                                    <td>${escapeHtml(post.format_type)}</td>
                                    <td>${escapeHtml(String(post.published_at || '').slice(0, 16))}</td>
                                    <td>${formatNumber(post.impressions)}</td>
                                    <td>${formatNumber(post.reach)}</td>
                                    <td title="Likes: ${post.likes} | Comments: ${post.comments} | Shares: ${post.shares} | Saves: ${post.saves}">
                                        <strong>${formatNumber(post.interactions)}</strong>
                                    </td>
                                    <td>${post.engagement_rate}%</td>
                                </tr>
                            `).join('')}
                        </tbody>
                    </table>
                </div>
            `}
        </article>

        <h2 class="analytics-section-title">Planner Pipeline Health</h2>
        <div class="health-strip">
            <div class="health-pill"><span>Drafts</span><strong>${formatNumber(byStatus.draft)}</strong></div>
            <div class="health-pill"><span>Pending Approval</span><strong>${formatNumber(byStatus.pending_approval)}</strong></div>
            <div class="health-pill"><span>Scheduled</span><strong>${formatNumber(byStatus.scheduled)}</strong></div>
            <div class="health-pill"><span>Published</span><strong>${formatNumber(byStatus.published)}</strong></div>
            <div class="health-pill"><span>Failed</span><strong>${formatNumber(byStatus.failed)}</strong></div>
        </div>
    `;

    container.querySelectorAll('[data-analytics-platform]').forEach((btn) => {
        btn.addEventListener('click', () => {
            analyticsState.platform = btn.dataset.analyticsPlatform || 'all';
            loadAnalytics(analyticsState.workspaceId);
        });
    });

    container.querySelector('#analytics-days-select')?.addEventListener('change', (e) => {
        analyticsState.days = Number(e.target.value || 30);
        loadAnalytics(analyticsState.workspaceId);
    });

    container.querySelector('#analytics-sort-select')?.addEventListener('change', (e) => {
        analyticsState.sortBy = e.target.value || 'interactions';
        renderAnalyticsView(container);
    });

    container.querySelector('#analytics-sync-btn')?.addEventListener('click', async () => {
        if (!analyticsState.workspaceId || analyticsState.syncing) return;
        analyticsState.syncing = true;
        renderAnalyticsView(container);
        try {
            const res = await api.syncAnalytics(analyticsState.workspaceId);
            const errs = res.sync?.errors || [];
            if (errs.length > 0) {
                alert(`Synced with ${errs.length} notice(s):\n${errs.slice(0, 3).join('\n')}`);
            }
        } catch (err) {
            alert(`Sync failed: ${err.message}`);
        } finally {
            analyticsState.syncing = false;
            await loadAnalytics(analyticsState.workspaceId);
        }
    });
}

export async function loadAnalytics(workspaceId) {
    const container = document.getElementById('analytics-view');
    if (!container || !workspaceId) return;
    analyticsState.workspaceId = workspaceId;
    try {
        analyticsState.data = await api.getAnalytics(workspaceId, analyticsState.days, analyticsState.platform);
        renderAnalyticsView(container);
    } catch (err) {
        container.innerHTML = `<div class="analytics-empty">Could not load analytics: ${escapeHtml(err.message)}</div>`;
    }
}
