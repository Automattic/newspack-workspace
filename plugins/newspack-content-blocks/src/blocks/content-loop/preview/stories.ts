export type SampleAuthor = { name: string; slug: string };

export type SampleStory = {
	title: string;
	excerpt: string;
	slug: string;
	image: string;
	alt: string;
	category: string;
	author: SampleAuthor;
	hoursAgo: number;
	tagLabels?: string[];
	sponsor?: string;
};

const MARCUS = { name: 'Marcus Reilly', slug: 'marcus-reilly' };
const HAL = { name: 'Hal Brennan', slug: 'hal-brennan' };
const ROSA = { name: 'Rosa Delgado', slug: 'rosa-delgado' };
const ELLIS = { name: 'Ellis Thorne', slug: 'ellis-thorne' };
const WREN = { name: 'Wren Castellano', slug: 'wren-castellano' };
const DANA = { name: 'Dana Okafor', slug: 'dana-okafor' };
const CURTIS = { name: 'Curtis Falk', slug: 'curtis-falk' };
const PRIYA = { name: 'Priya Verma', slug: 'priya-verma' };
const SIMONE = { name: 'Simone Adeyemi', slug: 'simone-adeyemi' };
const NORA = { name: 'Nora Doyle', slug: 'nora-doyle' };
const THEO = { name: 'Theo Nakamura', slug: 'theo-nakamura' };

export const SAMPLE_AUTHORS: SampleAuthor[] = [ MARCUS, HAL, ROSA, ELLIS, WREN, DANA, CURTIS, PRIYA, SIMONE, NORA, THEO ];

/**
 * Stories shown in Content Loop previews, in the order a loop takes them.
 * They are stories from the Riverbend Gazette demo newspaper, with its sections and bylines. Photographs are
 * public domain or CC BY, credited in `src/assets/content-loop-previews/CREDITS.md`.
 */
export const SAMPLE_STORIES: SampleStory[] = [
	{
		title: 'Fell Street culvert bids come in $1.5 million over the estimate',
		excerpt:
			'Three contractors bid to replace the 1961 culverts under Fell Street, and the lowest came in well above what the city set aside for construction.',
		slug: 'fell-street-culvert-bids',
		image: 'culvert',
		alt: 'A shallow creek runs through a two-cell concrete culvert beneath a road with a metal guardrail.',
		category: 'News',
		author: MARCUS,
		hoursAgo: 2,
	},
	{
		title: "Prewitt's single in the 11th ends a long night at Cannery Field",
		excerpt:
			'The Otters beat the Quincy Watermen 4-3 in 11 innings, on a night when Grant Willis deserved better and the scorebook ran out of tidy columns.',
		slug: 'otters-walkoff-eleventh',
		image: 'otters',
		alt: 'A bucket of scuffed baseballs rests on weathered wooden boards.',
		category: 'Sports',
		author: HAL,
		hoursAgo: 5,
	},
	{
		title: 'How the Marlowe keeps 1,100 seats alive in a small city',
		excerpt:
			'The 1927 movie palace downtown survives on a braid of film, touring music and rentals, plus a projectionist who can still run the formats everyone else threw away.',
		slug: 'marlowe-single-screen',
		image: 'marlowe',
		alt: 'Rows of empty seats face the stage in an ornate old movie palace.',
		category: 'Arts & Culture',
		author: ROSA,
		hoursAgo: 9,
		tagLabels: [ 'Long read' ],
	},
	{
		title: 'The Kettle River is coming back, one mussel at a time',
		excerpt:
			'Survey crews from the Kettle Watershed Institute counted 14 native mussel species in the river this summer, nine more than they found in 2001.',
		slug: 'kettle-river-comeback',
		image: 'river',
		alt: 'Morning mist hangs over a calm tree-lined river at sunrise.',
		category: 'Environment',
		author: ELLIS,
		hoursAgo: 14,
		tagLabels: [ 'Long read' ],
	},
	{
		title: 'The county fair assembles itself in six pictures',
		excerpt:
			"In the setup days before the gates open on Route 9, the fairgrounds belong to a small crew, a lot of empty buildings and the year's best light.",
		slug: 'fairgrounds-before-the-fair',
		image: 'fair',
		alt: 'Empty metal bleachers stand at the edge of the fairgrounds field.',
		category: 'Arts & Culture',
		author: WREN,
		hoursAgo: 20,
		sponsor: 'Halloway Grain',
	},
	{
		title: "Union Depot is the city's living room",
		excerpt:
			'A column on the one building where the whole city still crosses paths, and the civic work a good waiting room does without anyone planning it.',
		slug: 'union-depot-living-room',
		image: 'depot',
		alt: 'A long oak bench with wooden armrests between its seats stands empty beside the windows of a station waiting room.',
		category: 'Opinion',
		author: DANA,
		hoursAgo: 26,
	},
	{
		title: 'Bus ridership climbs for a third straight year',
		excerpt:
			'Riverbend Transit logged about 2.6 million trips over the past year, up 9%, with the Route 5 between Union Depot and Northgate carrying the most riders.',
		slug: 'bus-ridership-climbs',
		image: 'bus',
		alt: 'Seated passengers fill a bus cabin seen from the back row.',
		category: 'News',
		author: MARCUS,
		hoursAgo: 31,
	},
	{
		title: 'Foundry Row learns to make a living between match nights',
		excerpt:
			"The Gantry rings up 10 ordinary Tuesdays' worth of sales on a single Riverbend FC match night, and there are only about 30 of those a year.",
		slug: 'foundry-row-between-match-nights',
		image: 'foundry',
		alt: 'A row of empty wooden stools runs the length of a bar counter.',
		category: 'Business',
		author: CURTIS,
		hoursAgo: 40,
		tagLabels: [ 'Long read' ],
	},
	{
		title: 'Riverbend schools launch text alerts for late buses',
		excerpt:
			'Families will get a text when a route runs more than 10 minutes behind, replacing the phone tree that reached parents after the bus did.',
		slug: 'school-bus-delay-alerts',
		image: 'school-buses',
		alt: 'Yellow school buses wait in a row at the curb outside a school, with bare trees behind them.',
		category: 'Education',
		author: PRIYA,
		hoursAgo: 49,
	},
	{
		title: 'Sensors on the 1936 bridge now tell the city how the steel feels',
		excerpt:
			'Strain gauges fitted during the expansion joint replacement stream data to a Riverbend State lab, replacing guesswork about the truss with measurements.',
		slug: 'bridge-strain-sensors',
		image: 'bridge',
		alt: 'Riveted steel beams cross beneath the deck of an old truss bridge.',
		category: 'Science & Technology',
		author: SIMONE,
		hoursAgo: 58,
	},
	{
		title: 'Riverbend Memorial builds a residency to keep new nurses',
		excerpt:
			"The hospital's first nurse residency pairs 24 new graduates with mentors for a full year, an answer to losing a quarter of its new nurses within two years.",
		slug: 'memorial-nurse-residency',
		image: 'stethoscope',
		alt: 'A stethoscope rests on a white desk beside a laptop.',
		category: 'Health',
		author: NORA,
		hoursAgo: 70,
	},
	{
		title: "At Bela's Table, the third generation guards the paprikash",
		excerpt:
			'Marta Fodor runs the Fell Street dining room her grandfather opened in 1968, where the menu changes reluctantly and the regulars would riot if it did not.',
		slug: 'belas-table-third-generation',
		image: 'belas',
		alt: 'A bowl of paprika-red stew sits ready on a plate.',
		category: 'Food & Drink',
		author: THEO,
		hoursAgo: 80,
		tagLabels: [ 'Long read' ],
	},
];
