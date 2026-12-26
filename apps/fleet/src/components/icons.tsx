/** The portal's line icons (approved design). Decorative: always aria-hidden. */
type P = { size?: number };

const base = (size: number) => ({
  width: size,
  height: size,
  viewBox: "0 0 24 24",
  fill: "none",
  stroke: "currentColor",
  strokeWidth: 1.8,
  strokeLinecap: "round" as const,
  strokeLinejoin: "round" as const,
  "aria-hidden": true,
});

export const MapIcon = ({ size = 18 }: P) => (
  <svg {...base(size)}>
    <path d="M9 4 3 6.5v13.5l6-2.5 6 2.5 6-2.5V4l-6 2.5z" />
    <path d="M9 4v13.5M15 6.5V20" />
  </svg>
);

export const DriversIcon = ({ size = 18 }: P) => (
  <svg {...base(size)}>
    <circle cx="9" cy="8" r="3.5" />
    <path d="M2.5 20c.8-3.6 3.4-5.5 6.5-5.5s5.7 1.9 6.5 5.5M16 4.5a3.5 3.5 0 0 1 0 7M18.5 14.8c1.7.8 2.7 2.5 3 5.2" />
  </svg>
);

export const CalendarIcon = ({ size = 18 }: P) => (
  <svg {...base(size)}>
    <rect x="3" y="5" width="18" height="16" rx="2" />
    <path d="M3 10h18M8 3v4M16 3v4" />
  </svg>
);

export const CashIcon = ({ size = 18 }: P) => (
  <svg {...base(size)}>
    <rect x="2.5" y="6" width="19" height="12" rx="2" />
    <circle cx="12" cy="12" r="2.5" />
  </svg>
);

export const TeamIcon = ({ size = 18 }: P) => (
  <svg {...base(size)}>
    <circle cx="12" cy="8" r="3.5" />
    <path d="M5 20c.9-3.8 3.6-5.8 7-5.8s6.1 2 7 5.8" />
  </svg>
);

export const SearchIcon = ({ size = 15 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <circle cx="11" cy="11" r="7" />
    <path d="m20 20-3.5-3.5" />
  </svg>
);

export const PhoneIcon = ({ size = 16 }: P) => (
  <svg {...base(size)}>
    <path d="M5 4h4l2 5-2.5 1.5a11 11 0 0 0 5 5L15 13l5 2v4a2 2 0 0 1-2 2A16 16 0 0 1 3 6a2 2 0 0 1 2-2" />
  </svg>
);

export const ChatIcon = ({ size = 16 }: P) => (
  <svg {...base(size)}>
    <path d="M21 12a8 8 0 0 1-11.6 7.1L4 20l1-4.6A8 8 0 1 1 21 12z" />
  </svg>
);

export const ChevronLeft = ({ size = 16 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <path d="m15 18-6-6 6-6" />
  </svg>
);

export const ChevronRight = ({ size = 16 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <path d="m9 18 6-6-6-6" />
  </svg>
);

export const PlusIcon = ({ size = 16 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <path d="M12 5v14M5 12h14" />
  </svg>
);

export const BurgerIcon = ({ size = 14 }: P) => (
  <svg {...base(size)} strokeWidth={2.2}>
    <path d="M4 11h16M5 15h14a3 3 0 0 1-3 4H8a3 3 0 0 1-3-4zM6 11a6 6 0 0 1 12 0" />
  </svg>
);

/* Portal redesign (Dec 2026): the design's own side bar and top bar icons. */
export const PinIcon = ({ size = 17 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <path d="M12 21s-7-6.3-7-12a7 7 0 0 1 14 0c0 5.7-7 12-7 12z" />
    <circle cx="12" cy="9" r="2.5" />
  </svg>
);

export const MotoIcon = ({ size = 17 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <circle cx="6" cy="17" r="3" />
    <circle cx="18" cy="17" r="3" />
    <path d="M9 17h6l-3-7h4M6 17l3-7" />
  </svg>
);

export const CardIcon = ({ size = 17 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <rect x="3" y="6" width="18" height="13" rx="2" />
    <path d="M3 10h18M7 15h3" />
  </svg>
);

export const PeopleIcon = ({ size = 17 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <circle cx="9" cy="8" r="3.5" />
    <path d="M2.5 20a6.5 6.5 0 0 1 13 0M16 4.5a3.5 3.5 0 0 1 0 7M18 20a6 6 0 0 0-2.5-5" />
  </svg>
);

export const BellIcon = ({ size = 18 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <path d="M6 8a6 6 0 0 1 12 0c0 7 3 8 3 8H3s3-1 3-8M10 20a2 2 0 0 0 4 0" />
  </svg>
);

export const UploadIcon = ({ size = 16 }: P) => (
  <svg {...base(size)} strokeWidth={2}>
    <path d="M12 16V4M7 9l5-5 5 5M5 20h14" />
  </svg>
);

export const CheckIcon = ({ size = 16 }: P) => (
  <svg {...base(size)} strokeWidth={2.2}>
    <path d="m5 12.5 4.5 4.5L19 7.5" />
  </svg>
);
