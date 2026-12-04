import http from 'k6/http';
import { check } from 'k6';

const baseUrl = (__ENV.BASE_URL || 'http://localhost:8888').replace(/\/$/, '');
const baseline = Number(__ENV.BASELINE_JOURNEYS_PER_SECOND || 1);
const shop = __ENV.SHOP_PATH || '/shop/';
const product = __ENV.PRODUCT_PATH || '/product/labial-de-ejemplo/';

if (!Number.isSafeInteger(baseline) || baseline < 1) {
	throw new Error('BASELINE_JOURNEYS_PER_SECOND debe ser un entero positivo.');
}

export const options = {
	scenarios: {
		catalog: {
			executor: 'constant-arrival-rate',
			rate: baseline * 3,
			timeUnit: '1s',
			duration: __ENV.DURATION || '30s',
			preAllocatedVUs: Math.max(6, baseline * 6),
		},
	},
	thresholds: {
		checks: ['rate==1'],
		http_req_failed: ['rate<0.01'],
		http_req_duration: ['p(95)<1500'],
		dropped_iterations: ['count==0'],
	},
};

export default function () {
	const headers = __ENV.SHOP_HOST ? { Host: __ENV.SHOP_HOST } : {};
	const destinations = [
		['home', '/'],
		['listado', shop],
		['listado_tono', shop + '?tono=claro'],
		['ficha', product],
	];
	for (const [name, path] of destinations) {
		const response = http.get(baseUrl + path, { headers, tags: { name }, redirects: 0 });
		check(response, {
			'HTML 200': (result) => result.status === 200 && /text\/html/i.test(result.headers['Content-Type'] || ''),
		});
	}
}
