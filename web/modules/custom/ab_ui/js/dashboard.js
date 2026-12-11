/**
 * @file
 * Draws the dashboard charts from counts already printed on the page.
 */

(function (Drupal, once) {

  'use strict';

  const STATUS_KEYS = [
    'backlog',
    'ready',
    'in_progress',
    'in_review',
    'done',
    'cancelled',
  ];

  /**
   * Skips the entrance animation when the person asked for less motion.
   */
  function motion() {
    if (window.matchMedia('(prefers-reduced-motion: reduce)').matches) {
      return false;
    }
    return {duration: 700};
  }

  /**
   * Tooltip text is the label and the stored count.
   */
  function countLabel(item, value) {
    return item + ': ' + value;
  }

  /**
   * Reads one status row printed next to the donut.
   */
  function statusRows(root) {
    const rows = [];
    root.querySelectorAll('[data-ab-chart-source] li[data-key]').forEach(function (item) {
      rows.push({
        key: item.getAttribute('data-key') || '',
        label: item.getAttribute('data-label') || '',
        value: Number(item.getAttribute('data-value')) || 0,
        color: item.getAttribute('data-color') || '#64748b',
      });
    });
    return rows;
  }

  /**
   * Donut of task statuses. Zero slices stay in the legend only.
   */
  function drawStatus(canvas) {
    const panel = canvas.closest('[data-ab-chart-panel]');
    if (!panel) {
      return;
    }
    const slices = statusRows(panel).filter(function (row) {
      return row.value > 0;
    });
    if (slices.length === 0) {
      return;
    }
    new Chart(canvas, {
      type: 'doughnut',
      data: {
        labels: slices.map(function (row) {
          return row.label;
        }),
        datasets: [{
          data: slices.map(function (row) {
            return row.value;
          }),
          backgroundColor: slices.map(function (row) {
            return row.color;
          }),
          borderWidth: 0,
          hoverOffset: 6,
        }],
      },
      options: {
        cutout: '68%',
        responsive: true,
        maintainAspectRatio: true,
        aspectRatio: 1,
        animation: motion(),
        plugins: {
          legend: {display: false},
          tooltip: {
            backgroundColor: '#0d1928',
            borderColor: '#26394d',
            borderWidth: 1,
            titleColor: '#edf4ff',
            bodyColor: '#edf4ff',
            callbacks: {
              label: function (item) {
                return countLabel(item.label, item.parsed);
              },
            },
          },
        },
      },
    });
    canvas.setAttribute('role', 'presentation');
  }

  /**
   * Stacked bars, one per board, using the same status colors.
   */
  function drawBoards(canvas) {
    const panel = canvas.closest('[data-ab-chart-panel]');
    const dashboard = canvas.closest('.ab-dashboard');
    if (!panel || !dashboard) {
      return;
    }
    const rows = panel.querySelectorAll('[data-board-name]');
    if (rows.length < 2) {
      return;
    }
    const meta = {};
    statusRows(dashboard).forEach(function (row) {
      meta[row.key] = row;
    });
    const labels = [];
    const series = {};
    STATUS_KEYS.forEach(function (key) {
      series[key] = [];
    });
    rows.forEach(function (row) {
      labels.push(row.getAttribute('data-board-name') || '');
      STATUS_KEYS.forEach(function (key) {
        const attr = 'data-' + key.replace(/_/g, '-');
        series[key].push(Number(row.getAttribute(attr)) || 0);
      });
    });
    const box = canvas.parentElement;
    if (box) {
      box.style.height = String(Math.max(labels.length * 36 + 8, 88)) + 'px';
    }
    new Chart(canvas, {
      type: 'bar',
      data: {
        labels: labels,
        datasets: STATUS_KEYS.map(function (key) {
          const row = meta[key] || {label: key, color: '#64748b'};
          return {
            label: row.label,
            data: series[key],
            backgroundColor: row.color,
            borderWidth: 0,
            borderRadius: 4,
            stack: 'tasks',
            maxBarThickness: 16,
          };
        }),
      },
      options: {
        indexAxis: 'y',
        responsive: true,
        maintainAspectRatio: false,
        animation: motion(),
        plugins: {
          legend: {display: false},
          tooltip: {
            backgroundColor: '#0d1928',
            borderColor: '#26394d',
            borderWidth: 1,
            titleColor: '#edf4ff',
            bodyColor: '#edf4ff',
            callbacks: {
              label: function (item) {
                return countLabel(item.dataset.label, item.parsed.x);
              },
            },
          },
        },
        scales: {
          x: {
            stacked: true,
            beginAtZero: true,
            ticks: {precision: 0, color: '#97a9bc'},
            grid: {color: '#1e3344'},
            border: {display: false},
          },
          y: {
            stacked: true,
            ticks: {
              color: '#edf4ff',
              callback: function (value) {
                const label = this.getLabelForValue(value);
                if (typeof label === 'string' && label.length > 22) {
                  return label.slice(0, 21) + '…';
                }
                return label;
              },
            },
            grid: {display: false},
            border: {display: false},
          },
        },
      },
    });
    canvas.setAttribute('role', 'presentation');
  }

  /**
   * Picks the chart that matches the canvas marker.
   */
  function draw(canvas) {
    const kind = canvas.getAttribute('data-ab-chart');
    if (kind === 'status') {
      drawStatus(canvas);
      return;
    }
    if (kind === 'boards') {
      drawBoards(canvas);
    }
  }

  Drupal.behaviors.abDashboardCharts = {
    attach: function (context) {
      if (typeof Chart === 'undefined') {
        return;
      }
      Chart.defaults.color = '#97a9bc';
      Chart.defaults.font.family = 'Inter, Segoe UI, sans-serif';
      once('ab-dashboard-chart', '[data-ab-chart]', context).forEach(draw);
    },
    detach: function (context) {
      if (typeof Chart === 'undefined') {
        return;
      }
      once.remove('ab-dashboard-chart', '[data-ab-chart]', context).forEach(function (canvas) {
        const chart = Chart.getChart(canvas);
        if (chart) {
          chart.destroy();
        }
      });
    },
  };

})(Drupal, once);
