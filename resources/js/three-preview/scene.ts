import * as THREE from 'three';
import { GLTFLoader } from 'three/examples/jsm/loaders/GLTFLoader.js';
import { MeshoptDecoder } from 'three/examples/jsm/libs/meshopt_decoder.module.js';
import { RoomEnvironment } from 'three/examples/jsm/environments/RoomEnvironment.js';

const MAX_DEVICE_PIXEL_RATIO = 2;
/** Petit écran ou toucher : moins de pixels, pas d'ombres portées, décor allégé. */
const COMPACT_PIXEL_RATIO = 1.5;
const MODEL_URL = '/models/amg-gt-roadster.glb';
const CAR_LENGTH = 4.6;
const ROAD_HALF_WIDTH = 4.4;
const KERB_WIDTH = 0.5;
const SHOULDER_WIDTH = 5;
const SIGN_WIDTH = 6.4;
const SIGN_HEIGHT = 4;
const SIGN_CENTER_Y = 4.7;
const SIGN_LATERAL = 9.2;
/** Vitesse maximale de la progression (part du parcours par seconde) : évite de semer la voiture si l'on défile trop vite. */
const MAX_PROGRESS_SPEED = 0.2;
/** Vitesse maximale prise en compte pour la dynamique de la caisse, la fumée et le compteur (m/s ≈ 144 km/h). */
const MAX_SPEED = 40;
/** Empattement (m) pour le braquage, et plage du compteur (km/h). */
const WHEEL_BASE = 2.7;
const GAUGE_MAX_KMH = 180;
/** Orbite de la caméra au repos : vitesse (rad/s) et délai avant qu'elle démarre (s). */
const ORBIT_SPEED = 0.13;
const ORBIT_DELAY = 1.4;
/** Portion de la courbe parcourue pendant le défilement. */
const U_START = 0.03;
const U_SPAN = 0.93;
const PAINT = new THREE.Color('#9b1217');
const NIGHT = '#0b090a';

// Deux ciels : nuit (fond onyx, étoiles claires) et jour (fond blanc, étoiles noires), selon le thème du site.
const PALETTES = {
    dark: { sky: NIGHT, ground: '#0a0809', shoulder: '#120f11', mountain: '#150f12', tree: '#0e1b14', trunk: '#1a1210', rock: '#1b1618', star: '#f5f3f4', starOpacity: 1, moon: '#e5383b', moonAdditive: true, moonOpacity: 0.7, hemiSky: '#7a86a0', hemiGround: '#1a0b0c', hemiIntensity: 0.4, fogNear: 30, fogFar: 150 },
    light: { sky: '#f5f3f4', ground: '#cdc8c7', shoulder: '#bcb6b6', mountain: '#aba4a6', tree: '#6a7a70', trunk: '#5b4f4a', rock: '#9c9596', star: '#0b090a', starOpacity: 0.95, moon: '#0b090a', moonAdditive: false, moonOpacity: 0.1, hemiSky: '#ffffff', hemiGround: '#b8b1b2', hemiIntensity: 1.15, fogNear: 45, fogFar: 190 },
} as const;

const isLightTheme = (): boolean => {
    const set = document.documentElement.dataset.theme;
    return set === 'light' || (set !== 'dark' && window.matchMedia('(prefers-color-scheme: light)').matches);
};

const clamp = (value: number, min: number, max: number): number => Math.min(Math.max(value, min), max);
const smooth = (edge0: number, edge1: number, value: number): number => {
    const t = clamp((value - edge0) / (edge1 - edge0), 0, 1);
    return t * t * (3 - 2 * t);
};
const lerp = (a: number, b: number, t: number): number => a + (b - a) * t;
const damp = (rate: number, delta: number): number => 1 - Math.exp(-rate * delta);

const supportsWebGl = (): boolean => {
    try {
        const canvas = document.createElement('canvas');
        return Boolean(canvas.getContext('webgl2') ?? canvas.getContext('webgl'));
    } catch {
        return false;
    }
};

const canvasTexture = (width: number, height: number, draw: (ctx: CanvasRenderingContext2D) => void): THREE.CanvasTexture => {
    const canvas = document.createElement('canvas');
    canvas.width = width;
    canvas.height = height;
    const ctx = canvas.getContext('2d');
    if (ctx) {
        draw(ctx);
    }
    const texture = new THREE.CanvasTexture(canvas);
    texture.colorSpace = THREE.SRGBColorSpace;
    texture.wrapS = THREE.RepeatWrapping;
    texture.wrapT = THREE.RepeatWrapping;
    texture.anisotropy = 8;
    return texture;
};

const makeAsphaltTexture = (): THREE.CanvasTexture =>
    canvasTexture(512, 512, (ctx) => {
        ctx.fillStyle = '#1a171b';
        ctx.fillRect(0, 0, 512, 512);
        // Taches larges (usure, rapiéçage) pour casser la répétition
        for (let i = 0; i < 46; i++) {
            const x = Math.random() * 512;
            const y = Math.random() * 512;
            const r = 30 + Math.random() * 90;
            const tone = Math.random() < 0.5 ? 255 : 0;
            const blotch = ctx.createRadialGradient(x, y, 0, x, y, r);
            blotch.addColorStop(0, `rgba(${tone},${tone},${tone},${0.03 + Math.random() * 0.04})`);
            blotch.addColorStop(1, `rgba(${tone},${tone},${tone},0)`);
            ctx.fillStyle = blotch;
            ctx.fillRect(x - r, y - r, r * 2, r * 2);
        }
        // Grain d'enrobé : gravillons fins et quelques éclats plus clairs
        for (let i = 0; i < 16000; i++) {
            const g = 20 + Math.random() * 36;
            ctx.fillStyle = `rgb(${g + 3}, ${g}, ${g + 2})`;
            ctx.fillRect(Math.random() * 512, Math.random() * 512, 1 + Math.random() * 2, 1 + Math.random() * 2);
        }
        for (let i = 0; i < 700; i++) {
            ctx.fillStyle = `rgba(190, 184, 186, ${0.08 + Math.random() * 0.14})`;
            ctx.fillRect(Math.random() * 512, Math.random() * 512, 1, 1 + Math.random() * 1.5);
        }
        // Lignes de rive pleines
        ctx.fillStyle = '#d9d6d6';
        ctx.fillRect(14, 0, 8, 512);
        ctx.fillRect(490, 0, 8, 512);
        // Axe pointillé
        ctx.fillStyle = '#e5383b';
        ctx.fillRect(252, 40, 8, 190);
        ctx.fillRect(252, 296, 8, 190);
    });

const makeKerbTexture = (): THREE.CanvasTexture =>
    canvasTexture(64, 128, (ctx) => {
        ctx.fillStyle = '#e5383b';
        ctx.fillRect(0, 0, 64, 64);
        ctx.fillStyle = '#f2eeee';
        ctx.fillRect(0, 64, 64, 64);
    });

const makeGlowTexture = (color: string): THREE.CanvasTexture =>
    canvasTexture(128, 128, (ctx) => {
        const gradient = ctx.createRadialGradient(64, 64, 0, 64, 64, 64);
        gradient.addColorStop(0, color);
        gradient.addColorStop(0.35, `${color}66`);
        gradient.addColorStop(1, `${color}00`);
        ctx.fillStyle = gradient;
        ctx.fillRect(0, 0, 128, 128);
    });

const makeShadowTexture = (): THREE.CanvasTexture =>
    canvasTexture(128, 128, (ctx) => {
        const gradient = ctx.createRadialGradient(64, 64, 0, 64, 64, 64);
        gradient.addColorStop(0, 'rgba(0,0,0,0.9)');
        gradient.addColorStop(0.6, 'rgba(0,0,0,0.45)');
        gradient.addColorStop(1, 'rgba(0,0,0,0)');
        ctx.fillStyle = gradient;
        ctx.fillRect(0, 0, 128, 128);
    });

interface SignCard {
    kind: string;
    period: string;
    title: string;
    org: string;
    summary: string;
    highlights: string[];
    counter: string;
    number: number;
}

const wrapText = (ctx: CanvasRenderingContext2D, text: string, maxWidth: number, maxLines: number): string[] => {
    const words = text.split(/\s+/).filter(Boolean);
    const lines: string[] = [];
    let line = '';
    for (const word of words) {
        const attempt = line ? `${line} ${word}` : word;
        if (ctx.measureText(attempt).width > maxWidth && line) {
            lines.push(line);
            line = word;
        } else {
            line = attempt;
        }
    }
    if (line) {
        lines.push(line);
    }
    if (lines.length > maxLines) {
        const kept = lines.slice(0, maxLines);
        let last = kept[maxLines - 1] ?? '';
        while (last.length > 1 && ctx.measureText(`${last}…`).width > maxWidth) {
            last = last.slice(0, -1);
        }
        kept[maxLines - 1] = `${last.trimEnd()}…`;
        return kept;
    }
    return lines;
};

const roundedRect = (ctx: CanvasRenderingContext2D, x: number, y: number, w: number, h: number, r: number): void => {
    ctx.beginPath();
    ctx.moveTo(x + r, y);
    ctx.arcTo(x + w, y, x + w, y + h, r);
    ctx.arcTo(x + w, y + h, x, y + h, r);
    ctx.arcTo(x, y + h, x, y, r);
    ctx.arcTo(x, y, x + w, y, r);
    ctx.closePath();
};

/** Face du panneau : feuille rétro-réfléchissante sombre, liseré blanc, écusson numéroté et texte de l'étape. */
const makeSignTexture = (card: SignCard, fonts: { display: string; mono: string }, anisotropy: number): THREE.CanvasTexture => {
    const width = 1600;
    const height = 1000;
    const texture = canvasTexture(width, height, (ctx) => {
        const base = ctx.createLinearGradient(0, 0, width, height);
        base.addColorStop(0, '#1b2024');
        base.addColorStop(1, '#0d1013');
        ctx.fillStyle = base;
        ctx.fillRect(0, 0, width, height);

        // Grain de la feuille rétro-réfléchissante
        for (let i = 0; i < 14000; i++) {
            ctx.fillStyle = `rgba(255,255,255,${Math.random() * 0.045})`;
            ctx.fillRect(Math.random() * width, Math.random() * height, 2, 2);
        }

        // Liseré blanc arrondi et filet rouge intérieur
        ctx.lineWidth = 26;
        ctx.strokeStyle = '#f5f3f4';
        roundedRect(ctx, 22, 22, width - 44, height - 44, 56);
        ctx.stroke();
        ctx.lineWidth = 5;
        ctx.strokeStyle = '#e5383b';
        roundedRect(ctx, 58, 58, width - 116, height - 116, 34);
        ctx.stroke();

        const left = 112;
        const textWidth = 1090;
        ctx.textBaseline = 'alphabetic';

        // Pastille du type d'étape + période
        ctx.font = `700 34px ${fonts.mono}`;
        const kind = card.kind.toUpperCase();
        const pillWidth = ctx.measureText(kind).width + 52;
        ctx.fillStyle = '#e5383b';
        roundedRect(ctx, left, 112, pillWidth, 58, 29);
        ctx.fill();
        ctx.fillStyle = '#ffffff';
        ctx.fillText(kind, left + 26, 152);
        ctx.font = `500 40px ${fonts.mono}`;
        ctx.fillStyle = '#d9d4d4';
        ctx.fillText(card.period, left + pillWidth + 34, 154);

        // Titre (3 lignes au plus, la taille s'adapte)
        ctx.fillStyle = '#ffffff';
        let size = 112;
        let lines: string[] = [];
        for (; size >= 62; size -= 6) {
            ctx.font = `700 ${size}px ${fonts.display}`;
            lines = wrapText(ctx, card.title, textWidth, 3);
            if (lines.length <= 2 || size <= 74) {
                break;
            }
        }
        let y = 262;
        for (const line of lines) {
            ctx.fillText(line, left, y);
            y += size * 1.04;
        }

        // Organisation
        if (card.org) {
            ctx.font = `600 58px ${fonts.display}`;
            ctx.fillStyle = '#ff7a7d';
            const [org] = wrapText(ctx, card.org, textWidth + 200, 1);
            ctx.fillText(org ?? '', left, y + 18);
            y += 76;
        }

        // Séparateur
        ctx.fillStyle = 'rgba(255,255,255,0.22)';
        ctx.fillRect(left, y + 18, width - left * 2, 3);
        y += 74;

        // Résumé : la taille s'adapte pour que le texte tienne sans être coupé
        const footerY = height - 150;
        if (card.summary) {
            let summarySize = 42;
            let summaryLines: string[] = [];
            for (; summarySize >= 28; summarySize -= 2) {
                ctx.font = `400 ${summarySize}px ${fonts.display}`;
                summaryLines = wrapText(ctx, card.summary, width - left * 2, 12);
                if (summaryLines.length <= (card.highlights.length > 0 ? 3 : 5)) {
                    break;
                }
            }
            ctx.fillStyle = '#d9d4d4';
            for (const line of summaryLines) {
                ctx.fillText(line, left, y);
                y += summarySize * 1.38;
            }
            y += 14;
        }

        // Points clés : une ligne à puce par point, rédigée en entier (jamais tronquée)
        let bulletSize = 34;
        let bulletLines: string[][] = [];
        for (; bulletSize >= 22; bulletSize -= 2) {
            ctx.font = `500 ${bulletSize}px ${fonts.display}`;
            bulletLines = card.highlights.slice(0, 4).map((item) => wrapText(ctx, item, width - left * 2 - 40, 6));
            const total = bulletLines.reduce((sum, lines) => sum + lines.length, 0);
            if (y + total * bulletSize * 1.3 + bulletLines.length * 14 <= footerY) {
                break;
            }
        }
        ctx.font = `500 ${bulletSize}px ${fonts.display}`;
        for (const lines of bulletLines) {
            ctx.fillStyle = '#e5383b';
            ctx.fillText('›', left, y);
            ctx.fillStyle = '#f5f3f4';
            for (const line of lines) {
                ctx.fillText(line, left + 40, y);
                y += bulletSize * 1.3;
            }
            y += 14;
        }

        // Écusson numéroté (comme un panneau de route)
        const cx = width - 238;
        const cy = 220;
        ctx.fillStyle = '#f5f3f4';
        ctx.beginPath();
        ctx.arc(cx, cy, 112, 0, Math.PI * 2);
        ctx.fill();
        ctx.fillStyle = '#e5383b';
        ctx.beginPath();
        ctx.arc(cx, cy, 98, 0, Math.PI * 2);
        ctx.fill();
        ctx.fillStyle = '#ffffff';
        ctx.textAlign = 'center';
        ctx.font = `700 118px ${fonts.display}`;
        ctx.fillText(String(card.number).padStart(2, '0'), cx, cy + 40);

        // Pied : compteur et flèche
        ctx.font = `500 32px ${fonts.mono}`;
        ctx.fillStyle = '#8f8889';
        ctx.textAlign = 'left';
        ctx.fillText(card.counter.toUpperCase(), left, height - 100);
        ctx.textAlign = 'right';
        ctx.font = `700 64px ${fonts.display}`;
        ctx.fillStyle = '#e5383b';
        ctx.fillText('→', width - left, height - 92);
    });
    texture.wrapS = THREE.ClampToEdgeWrapping;
    texture.wrapT = THREE.ClampToEdgeWrapping;
    texture.anisotropy = anisotropy;
    return texture;
};

interface RoadSign {
    group: THREE.Group;
    face: THREE.MeshBasicMaterial;
    glow: THREE.Sprite;
}

/** Panneau de bord de route : plaque épaisse, deux poteaux, entretoises, lampadaire d'éclairage. */
const makeSign = (texture: THREE.Texture, glowTexture: THREE.Texture): RoadSign => {
    const group = new THREE.Group();
    const metal = new THREE.MeshStandardMaterial({ color: '#2b3034', metalness: 0.75, roughness: 0.45 });
    const darkMetal = new THREE.MeshStandardMaterial({ color: '#15181a', metalness: 0.6, roughness: 0.55 });
    const face = new THREE.MeshBasicMaterial({ map: texture, toneMapped: false });

    const plate = new THREE.Mesh(new THREE.BoxGeometry(SIGN_WIDTH, SIGN_HEIGHT, 0.14), [metal, metal, metal, metal, face, darkMetal]);
    plate.position.y = SIGN_CENTER_Y;
    const rim = new THREE.Mesh(new THREE.BoxGeometry(SIGN_WIDTH + 0.22, SIGN_HEIGHT + 0.22, 0.1), darkMetal);
    rim.position.set(0, SIGN_CENTER_Y, -0.04);
    group.add(rim, plate);

    // Poteaux (profilés), traverses et socle béton
    const postHeight = SIGN_CENTER_Y + SIGN_HEIGHT / 2 + 0.5;
    for (const x of [-SIGN_WIDTH * 0.3, SIGN_WIDTH * 0.3]) {
        const post = new THREE.Mesh(new THREE.BoxGeometry(0.2, postHeight, 0.2), metal);
        post.position.set(x, postHeight / 2 - 0.2, -0.28);
        const flange = new THREE.Mesh(new THREE.BoxGeometry(0.34, postHeight * 0.98, 0.05), darkMetal);
        flange.position.set(x, postHeight / 2 - 0.2, -0.38);
        const footing = new THREE.Mesh(new THREE.BoxGeometry(0.7, 0.35, 0.7), new THREE.MeshStandardMaterial({ color: '#4a4648', roughness: 1 }));
        footing.position.set(x, -0.05, -0.28);
        group.add(post, flange, footing);
    }
    for (const y of [SIGN_CENTER_Y - SIGN_HEIGHT * 0.32, SIGN_CENTER_Y + SIGN_HEIGHT * 0.32]) {
        const brace = new THREE.Mesh(new THREE.BoxGeometry(SIGN_WIDTH * 0.66, 0.14, 0.1), darkMetal);
        brace.position.set(0, y, -0.14);
        group.add(brace);
    }

    // Lampadaire fixé au haut du panneau, orienté vers lui
    const armBase = new THREE.Vector3(0, SIGN_CENTER_Y + SIGN_HEIGHT / 2 + 0.32, 0);
    const arm = new THREE.Mesh(new THREE.CylinderGeometry(0.045, 0.045, 1.5, 8), metal);
    arm.rotation.x = Math.PI / 2;
    arm.position.copy(armBase).add(new THREE.Vector3(0, 0.1, 0.75));
    const head = new THREE.Mesh(new THREE.BoxGeometry(1.1, 0.16, 0.32), new THREE.MeshBasicMaterial({ color: '#ffe3c2' }));
    head.position.copy(armBase).add(new THREE.Vector3(0, 0.12, 1.5));
    const glow = new THREE.Sprite(new THREE.SpriteMaterial({ map: glowTexture, blending: THREE.AdditiveBlending, depthWrite: false, fog: false, opacity: 0.55 }));
    glow.position.copy(head.position).add(new THREE.Vector3(0, -0.1, 0.05));
    glow.scale.setScalar(4.5);
    group.add(arm, head, glow);

    return { group, face, glow };
};

const restyleCar = (car: THREE.Object3D): { rear: THREE.Vector3; front: THREE.Vector3 } => {
    const rear = new THREE.Vector3();
    const front = new THREE.Vector3();
    let rearCount = 0;
    let frontCount = 0;
    car.updateMatrixWorld(true);

    car.traverse((object) => {
        const mesh = object as THREE.Mesh;
        if (!mesh.isMesh) {
            return;
        }
        const material = mesh.material as THREE.MeshStandardMaterial;
        const name = material.name;
        const center = new THREE.Box3().setFromObject(mesh).getCenter(new THREE.Vector3());

        if (name === 'body') {
            mesh.material = new THREE.MeshPhysicalMaterial({
                color: PAINT,
                metalness: 0.75,
                roughness: 0.28,
                clearcoat: 1,
                clearcoatRoughness: 0.05,
                envMapIntensity: 1.8,
            });
        } else if (name === 'glass' || name === 'd_glass') {
            material.opacity = 0.35;
            material.transparent = true;
            material.depthWrite = false;
        } else if (name.startsWith('brakes')) {
            material.color = new THREE.Color('#e5383b');
        } else if (name === 'r_lights') {
            material.emissive = new THREE.Color('#ff2a2e');
            material.emissiveIntensity = 1.6;
        } else if (name === 'lights') {
            material.emissive = new THREE.Color('#fff1e0');
            material.emissiveIntensity = 0.9;
        }

        if (name === 'r_lights') {
            rear.add(center);
            rearCount++;
        } else if (name === 'lights') {
            front.add(center);
            frontCount++;
        }
    });

    if (rearCount) {
        rear.divideScalar(rearCount);
    }
    if (frontCount) {
        front.divideScalar(frontCount);
    }

    return { rear, front };
};

interface Wheel {
    pivot: THREE.Group;
    radius: number;
    front: boolean;
}

interface CarRig {
    holder: THREE.Group;
    wheels: Wheel[];
    tailLights: THREE.Vector3[];
    headLights: THREE.Vector3[];
}

interface TriangleBucket {
    position: number[];
    normal: number[];
    uv: number[];
}

const meshesOf = (root: THREE.Object3D): THREE.Mesh[] => {
    const meshes: THREE.Mesh[] = [];
    root.traverse((object) => {
        if ((object as THREE.Mesh).isMesh) {
            meshes.push(object as THREE.Mesh);
        }
    });
    return meshes;
};

const materialName = (mesh: THREE.Mesh): string => (mesh.material as THREE.Material).name;

/**
 * Le modèle est fusionné par matériau : les quatre roues sont mélangées au reste de la carrosserie.
 * On repère les roues avec les pneus, puis on déplace les triangles qui leur appartiennent
 * dans un pivot par roue, afin de pouvoir les faire tourner.
 */
const splitWheels = async (holder: THREE.Group): Promise<Wheel[]> => {
    holder.updateMatrixWorld(true);
    const inverse = new THREE.Matrix4().copy(holder.matrixWorld).invert();
    const meshes = meshesOf(holder);
    const tires = meshes.filter((mesh) => materialName(mesh) === 'tire_mat4');
    if (tires.length === 0) {
        return [];
    }

    const point = new THREE.Vector3();
    const boxes = new Map<string, THREE.Box3>();
    for (const tire of tires) {
        const positions = tire.geometry.getAttribute('position');
        const matrix = new THREE.Matrix4().multiplyMatrices(inverse, tire.matrixWorld);
        for (let i = 0; i < positions.count; i++) {
            point.fromBufferAttribute(positions, i).applyMatrix4(matrix);
            const key = `${point.x > 0 ? 'r' : 'l'}${point.z > 0 ? 'b' : 'f'}`;
            const box = boxes.get(key) ?? new THREE.Box3();
            box.expandByPoint(point);
            boxes.set(key, box);
        }
    }

    const wheels = [...boxes.values()].map((box) => {
        const center = box.getCenter(new THREE.Vector3());
        const pivot = new THREE.Group();
        // Braquage (Y) appliqué après la rotation de la roue (X).
        pivot.rotation.order = 'YXZ';
        pivot.position.copy(center);
        return { box, center, pivot, radius: (box.max.y - box.min.y) / 2, buckets: new Map<THREE.Material, TriangleBucket>() };
    });

    // Zone qui englobe toutes les roues : la plupart des triangles (carrosserie, habitacle) sont écartés sans calcul.
    const reach = new THREE.Box3();
    wheels.forEach((wheel) => reach.union(wheel.box));
    reach.expandByScalar(Math.max(...wheels.map((wheel) => wheel.radius * 0.03), 0) + 0.03);
    // Travail découpé en tranches d'environ 8 ms : le défilement reste fluide pendant la préparation de la voiture.
    let sliceStart = performance.now();

    const a = new THREE.Vector3();
    const b = new THREE.Vector3();
    const c = new THREE.Vector3();
    const centroid = new THREE.Vector3();
    const normalMatrix = new THREE.Matrix3();
    const tmp = new THREE.Vector3();

    for (const mesh of meshes) {
        const name = materialName(mesh);
        const geometry = mesh.geometry;
        const index = geometry.getIndex();
        if (!index || name === 'body' || name === 'brakes_amg' || (mesh.material as THREE.Material).transparent) {
            continue;
        }
        const positions = geometry.getAttribute('position');
        const normals = geometry.getAttribute('normal');
        const uvs = geometry.getAttribute('uv');
        const matrix = new THREE.Matrix4().multiplyMatrices(inverse, mesh.matrixWorld);
        normalMatrix.getNormalMatrix(matrix);

        const kept: number[] = [];
        let moved = false;

        for (let t = 0; t < index.count; t += 3) {
            if (t % 3000 === 0 && performance.now() - sliceStart > 8) {
                await yieldToMain();
                sliceStart = performance.now();
            }
            const i0 = index.getX(t);
            const i1 = index.getX(t + 1);
            const i2 = index.getX(t + 2);
            a.fromBufferAttribute(positions, i0).applyMatrix4(matrix);
            b.fromBufferAttribute(positions, i1).applyMatrix4(matrix);
            c.fromBufferAttribute(positions, i2).applyMatrix4(matrix);
            centroid.copy(a).add(b).add(c).divideScalar(3);

            if (!reach.containsPoint(centroid)) {
                kept.push(i0, i1, i2);
                continue;
            }

            const wheel = wheels.find(
                (candidate) =>
                    Math.sign(centroid.x) === Math.sign(candidate.center.x) &&
                    centroid.x >= candidate.box.min.x - 0.03 &&
                    centroid.x <= candidate.box.max.x + 0.03 &&
                    Math.hypot(centroid.y - candidate.center.y, centroid.z - candidate.center.z) <= candidate.radius * 1.03,
            );

            if (!wheel) {
                kept.push(i0, i1, i2);
                continue;
            }

            moved = true;
            const material = mesh.material as THREE.Material;
            const bucket = wheel.buckets.get(material) ?? { position: [], normal: [], uv: [] };
            wheel.buckets.set(material, bucket);
            for (const [vertex, source] of [
                [a, i0],
                [b, i1],
                [c, i2],
            ] as const) {
                bucket.position.push(vertex.x - wheel.center.x, vertex.y - wheel.center.y, vertex.z - wheel.center.z);
                if (normals) {
                    tmp.fromBufferAttribute(normals, source).applyMatrix3(normalMatrix).normalize();
                    bucket.normal.push(tmp.x, tmp.y, tmp.z);
                }
                if (uvs) {
                    bucket.uv.push(uvs.getX(source), uvs.getY(source));
                }
            }
        }

        if (moved) {
            geometry.setIndex(kept);
        }
    }

    return wheels.map((wheel) => {
        for (const [material, bucket] of wheel.buckets) {
            const geometry = new THREE.BufferGeometry();
            geometry.setAttribute('position', new THREE.Float32BufferAttribute(bucket.position, 3));
            if (bucket.normal.length > 0) {
                geometry.setAttribute('normal', new THREE.Float32BufferAttribute(bucket.normal, 3));
            }
            if (bucket.uv.length > 0) {
                geometry.setAttribute('uv', new THREE.Float32BufferAttribute(bucket.uv, 2));
            }
            wheel.pivot.add(new THREE.Mesh(geometry, material));
        }
        holder.add(wheel.pivot);
        return { pivot: wheel.pivot, radius: wheel.radius, front: wheel.center.z < 0 };
    });
};

/** Positions des feux d'une matière donnée (arrière : `r_lights`, avant : `lights`) : un à gauche, un à droite, légèrement relevés. */
const findLamps = (holder: THREE.Group, material: string, endZ: number, minOffsetX: number): THREE.Vector3[] => {
    holder.updateMatrixWorld(true);
    const inverse = new THREE.Matrix4().copy(holder.matrixWorld).invert();
    const point = new THREE.Vector3();
    const left = new THREE.Box3();
    const right = new THREE.Box3();

    for (const mesh of meshesOf(holder).filter((item) => materialName(item) === material)) {
        const positions = mesh.geometry.getAttribute('position');
        const matrix = new THREE.Matrix4().multiplyMatrices(inverse, mesh.matrixWorld);
        for (let i = 0; i < positions.count; i++) {
            point.fromBufferAttribute(positions, i).applyMatrix4(matrix);
            (point.x < 0 ? left : right).expandByPoint(point);
        }
    }

    const sides = [left, right].map((box, index) => {
        if (box.isEmpty()) {
            return null;
        }
        const center = box.getCenter(new THREE.Vector3());
        // Un bloc unique centré donne deux feux écartés de part et d'autre de l'axe.
        center.x = (index === 0 ? -1 : 1) * Math.max(Math.abs(center.x), minOffsetX);
        return center;
    });

    const fallback = new THREE.Vector3(0.6, 0.75, endZ);
    const first = sides[0] ?? (sides[1] ? sides[1].clone().setX(-sides[1].x) : fallback.clone().setX(-0.6));
    const second = sides[1] ?? first.clone().setX(-first.x);
    return [first, second].map((light) => light.clone().add(new THREE.Vector3(0, 0.07, Math.sign(endZ) * 0.04)));
};

/** Charge la voiture : longueur sur Z, avant vers -Z, roues posées à y = 0. */
const loadCar = async (preloaded?: ArrayBuffer): Promise<CarRig> => {
    const loader = new GLTFLoader();
    // Décompression meshopt dans des workers : le thread principal reste libre pendant que la voiture se prépare.
    MeshoptDecoder.useWorkers(2);
    loader.setMeshoptDecoder(MeshoptDecoder);
    const gltf = preloaded ? await loader.parseAsync(preloaded, '/models/') : await loader.loadAsync(MODEL_URL);
    const model = gltf.scene;

    const { rear, front } = restyleCar(model);
    const box = new THREE.Box3().setFromObject(model);
    const size = box.getSize(new THREE.Vector3());
    const scale = CAR_LENGTH / Math.max(size.x, size.z);
    const wrapper = new THREE.Group();

    model.scale.setScalar(scale);
    model.position.sub(box.getCenter(new THREE.Vector3()).multiplyScalar(scale));

    const longAxisIsX = size.x > size.z;
    const axis = longAxisIsX ? 'x' : 'z';
    const rearIsPositive = rear[axis] > front[axis];

    if (longAxisIsX) {
        model.rotation.y = rearIsPositive ? -Math.PI / 2 : Math.PI / 2;
    } else if (!rearIsPositive) {
        model.rotation.y = Math.PI;
    }

    wrapper.add(model);
    const placed = new THREE.Box3().setFromObject(wrapper);
    wrapper.position.y -= placed.min.y;

    const holder = new THREE.Group();
    holder.add(wrapper);
    const wheels = await splitWheels(holder);
    return { holder, wheels, tailLights: findLamps(holder, 'r_lights', CAR_LENGTH / 2, 0.55), headLights: findLamps(holder, 'lights', -CAR_LENGTH / 2, 0.5) };
};

/** Ruban plat suivant la courbe (route, bas-côtés, vibreurs). */
const buildRibbon = (
    curve: THREE.CatmullRomCurve3,
    segments: number,
    inner: number,
    outer: number,
    height: (side: -1 | 1, edge: 'inner' | 'outer') => number,
    texture: THREE.Texture | null,
    uRepeat: number,
    material: THREE.MeshStandardMaterialParameters,
): THREE.Mesh => {
    const positions: number[] = [];
    const uvs: number[] = [];
    const indices: number[] = [];
    const length = curve.getLength();
    const up = new THREE.Vector3(0, 1, 0);
    const side = outer < 0 || inner < 0 ? -1 : 1;

    for (let i = 0; i <= segments; i++) {
        const t = i / segments;
        const point = curve.getPointAt(t);
        const tangent = curve.getTangentAt(t);
        const right = new THREE.Vector3().crossVectors(tangent, up).normalize();
        const a = point.clone().addScaledVector(right, inner);
        const b = point.clone().addScaledVector(right, outer);
        positions.push(a.x, height(side as -1 | 1, 'inner'), a.z, b.x, height(side as -1 | 1, 'outer'), b.z);
        const v = (t * length) / uRepeat;
        uvs.push(0, v, 1, v);
        if (i < segments) {
            const k = i * 2;
            indices.push(k, k + 1, k + 2, k + 1, k + 3, k + 2);
        }
    }

    const geometry = new THREE.BufferGeometry();
    geometry.setAttribute('position', new THREE.Float32BufferAttribute(positions, 3));
    geometry.setAttribute('uv', new THREE.Float32BufferAttribute(uvs, 2));
    geometry.setIndex(indices);
    geometry.computeVertexNormals();
    // Les normales doivent regarder vers le haut quel que soit l'ordre des sommets.
    const normal = geometry.getAttribute('normal');
    for (let i = 0; i < normal.count; i++) {
        if (normal.getY(i) < 0) {
            normal.setXYZ(i, -normal.getX(i), -normal.getY(i), -normal.getZ(i));
        }
    }

    return new THREE.Mesh(geometry, new THREE.MeshStandardMaterial({ ...material, map: texture, side: THREE.DoubleSide }));
};

// Rend la main au navigateur entre deux étapes lourdes du montage : le défilement reste fluide pendant la préparation.
const yieldToMain = (): Promise<void> => {
    const scheduler = (globalThis as { scheduler?: { yield?: () => Promise<void> } }).scheduler;
    return scheduler?.yield ? scheduler.yield() : new Promise((resolve) => setTimeout(resolve, 0));
};

export const mountThreePreview = async (container: HTMLElement, model?: ArrayBuffer): Promise<void> => {
    if (!supportsWebGl()) {
        throw new Error('WebGL is unavailable.');
    }

    const canvasHost = container.querySelector<HTMLElement>('[data-three-preview-canvas]');
    if (!canvasHost) {
        throw new Error('The Three.js canvas host is missing.');
    }

    const reducedMotion = window.matchMedia('(prefers-reduced-motion: reduce)').matches;

    const compact = window.matchMedia('(width <= 44rem), (pointer: coarse)').matches;

    const renderer = new THREE.WebGLRenderer({ alpha: false, antialias: true, powerPreference: compact ? 'default' : 'high-performance' });
    renderer.setPixelRatio(Math.min(window.devicePixelRatio, compact ? COMPACT_PIXEL_RATIO : MAX_DEVICE_PIXEL_RATIO));
    renderer.outputColorSpace = THREE.SRGBColorSpace;
    renderer.toneMapping = THREE.ACESFilmicToneMapping;
    renderer.toneMappingExposure = 1.15;
    // Ombres portées coûteuses : seulement sur grand écran (l'ombre de contact sous la voiture reste dessinée).
    renderer.shadowMap.enabled = !compact;
    renderer.shadowMap.type = THREE.PCFSoftShadowMap;
    renderer.domElement.setAttribute('aria-hidden', 'true');
    canvasHost.append(renderer.domElement);

    const scene = new THREE.Scene();
    const initialPalette = isLightTheme() ? PALETTES.light : PALETTES.dark;
    scene.background = new THREE.Color(initialPalette.sky);
    scene.fog = new THREE.Fog(initialPalette.sky, initialPalette.fogNear, initialPalette.fogFar);

    const pmrem = new THREE.PMREMGenerator(renderer);
    scene.environment = pmrem.fromScene(new RoomEnvironment(), 0.04).texture;
    scene.environmentIntensity = 0.65;
    await yieldToMain();

    const camera = new THREE.PerspectiveCamera(42, 1, 0.1, 400);

    const hemi = new THREE.HemisphereLight('#7a86a0', '#1a0b0c', 0.4);
    scene.add(hemi);
    const themedShoulders: THREE.MeshStandardMaterial[] = [];
    const rim = new THREE.DirectionalLight('#e5383b', 1.2);
    scene.add(rim, rim.target);
    const key = new THREE.DirectionalLight('#f5f3f4', 1.1);
    key.castShadow = !compact;
    key.shadow.mapSize.set(2048, 2048);
    Object.assign(key.shadow.camera, { left: -9, right: 9, top: 9, bottom: -9, near: 1, far: 40 });
    key.shadow.bias = -0.0004;
    key.shadow.normalBias = 0.03;
    scene.add(key, key.target);

    // Tracé : une route sinueuse en plan.
    const curve = new THREE.CatmullRomCurve3(
        [
            new THREE.Vector3(0, 0, 40),
            new THREE.Vector3(0, 0, 0),
            new THREE.Vector3(14, 0, -40),
            new THREE.Vector3(2, 0, -85),
            new THREE.Vector3(-18, 0, -130),
            new THREE.Vector3(-8, 0, -180),
            new THREE.Vector3(16, 0, -225),
            new THREE.Vector3(10, 0, -275),
            new THREE.Vector3(0, 0, -320),
        ],
        false,
        'centripetal',
    );
    const segments = compact ? 240 : 480;

    const asphalt = makeAsphaltTexture();
    const road = buildRibbon(curve, segments, -ROAD_HALF_WIDTH, ROAD_HALF_WIDTH, () => 0, asphalt, 8, { roughness: 0.94, metalness: 0, envMapIntensity: 0.3 });
    road.receiveShadow = true;
    scene.add(road);

    const kerbTexture = makeKerbTexture();
    const kerbMaterial = { roughness: 0.7, metalness: 0 };
    for (const sign of [-1, 1] as const) {
        const inner = sign * ROAD_HALF_WIDTH;
        const outer = sign * (ROAD_HALF_WIDTH + KERB_WIDTH);
        scene.add(buildRibbon(curve, segments, inner, outer, () => 0.02, kerbTexture, 1, kerbMaterial));
        const shoulder = buildRibbon(
            curve,
            segments,
            outer,
            sign * (ROAD_HALF_WIDTH + KERB_WIDTH + SHOULDER_WIDTH),
            (_s, edge) => (edge === 'inner' ? 0.02 : -0.25),
            null,
            1,
            { color: '#120f11', roughness: 1, metalness: 0 },
        );
        themedShoulders.push(shoulder.material as THREE.MeshStandardMaterial);
        scene.add(shoulder);
    }

    const groundMaterial = new THREE.MeshStandardMaterial({ color: '#0a0809', roughness: 1 });
    const ground = new THREE.Mesh(new THREE.PlaneGeometry(900, 900), groundMaterial);
    ground.rotation.x = -Math.PI / 2;
    ground.position.y = -0.3;
    scene.add(ground);

    // Glissières (poteaux) et lampadaires
    const up = new THREE.Vector3(0, 1, 0);
    const sideOffset = ROAD_HALF_WIDTH + KERB_WIDTH + SHOULDER_WIDTH + 0.4;
    const posts: THREE.Matrix4[] = [];
    const lamps: { position: THREE.Vector3; yaw: number }[] = [];
    const length = curve.getLength();
    for (let d = 0; d < length; d += 9) {
        const t = d / length;
        const point = curve.getPointAt(t);
        const tangent = curve.getTangentAt(t);
        const right = new THREE.Vector3().crossVectors(tangent, up).normalize();
        for (const sign of [-1, 1]) {
            const position = point.clone().addScaledVector(right, sign * sideOffset);
            position.y = 0.45;
            posts.push(new THREE.Matrix4().makeTranslation(position.x, position.y, position.z));
        }
    }
    for (let d = 14; d < length; d += 42) {
        const t = d / length;
        const point = curve.getPointAt(t);
        const tangent = curve.getTangentAt(t);
        const right = new THREE.Vector3().crossVectors(tangent, up).normalize();
        const sign = Math.round(d / 42) % 2 === 0 ? 1 : -1;
        lamps.push({ position: point.clone().addScaledVector(right, sign * (sideOffset + 0.6)), yaw: Math.atan2(-tangent.x, -tangent.z) });
    }

    const postMesh = new THREE.InstancedMesh(
        new THREE.BoxGeometry(0.14, 0.9, 0.14),
        new THREE.MeshStandardMaterial({ color: '#d9d6d6', emissive: '#e5383b', emissiveIntensity: 0.35, roughness: 0.5 }),
        posts.length,
    );
    posts.forEach((matrix, index) => postMesh.setMatrixAt(index, matrix));
    scene.add(postMesh);

    const poleMaterial = new THREE.MeshStandardMaterial({ color: '#23282c', metalness: 0.6, roughness: 0.5 });
    const glowTexture = makeGlowTexture('#ffb27a');
    for (const lamp of lamps) {
        const pole = new THREE.Mesh(new THREE.CylinderGeometry(0.07, 0.1, 7, 8), poleMaterial);
        pole.position.copy(lamp.position).setY(3.5);
        const head = new THREE.Mesh(new THREE.BoxGeometry(0.9, 0.12, 0.35), new THREE.MeshBasicMaterial({ color: '#ffd9b0' }));
        head.position.copy(lamp.position).setY(7);
        head.rotation.y = lamp.yaw;
        const glow = new THREE.Sprite(new THREE.SpriteMaterial({ map: glowTexture, blending: THREE.AdditiveBlending, depthWrite: false, fog: false }));
        glow.position.copy(head.position).setY(6.9);
        glow.scale.setScalar(6);
        scene.add(pole, head, glow);
    }

    // Montagnes lointaines (silhouettes basses)
    const mountainMaterial = new THREE.MeshStandardMaterial({ color: '#150f12', roughness: 1, flatShading: true });
    for (let i = 0; i < (compact ? 24 : 46); i++) {
        const t = Math.random();
        const point = curve.getPointAt(t);
        const tangent = curve.getTangentAt(t);
        const right = new THREE.Vector3().crossVectors(tangent, up).normalize();
        const sign = Math.random() < 0.5 ? -1 : 1;
        const distance = 55 + Math.random() * 90;
        const height = 14 + Math.random() * 34;
        const mountain = new THREE.Mesh(new THREE.ConeGeometry(10 + Math.random() * 18, height, 5 + Math.floor(Math.random() * 2)), mountainMaterial);
        mountain.position.copy(point).addScaledVector(right, sign * distance).setY(height / 2 - 0.5);
        mountain.rotation.y = Math.random() * Math.PI;
        scene.add(mountain);
    }

    // Sapins et rochers le long de la route : volumes instanciés (un appel de rendu par type)
    const treeCount = compact ? 70 : 170;
    const treeMaterial = new THREE.MeshStandardMaterial({ color: '#0e1b14', roughness: 1, flatShading: true });
    const trunkMaterial = new THREE.MeshStandardMaterial({ color: '#1a1210', roughness: 1 });
    const rockMaterial = new THREE.MeshStandardMaterial({ color: '#1b1618', roughness: 1, flatShading: true });
    const foliage = new THREE.InstancedMesh(new THREE.ConeGeometry(1.3, 4.4, 7), treeMaterial, treeCount * 2);
    const trunks = new THREE.InstancedMesh(new THREE.CylinderGeometry(0.12, 0.17, 1.4, 6), trunkMaterial, treeCount);
    const rockCount = compact ? 30 : 80;
    const rocks = new THREE.InstancedMesh(new THREE.DodecahedronGeometry(0.7, 0), rockMaterial, rockCount);
    const dummy = new THREE.Object3D();
    const placeAside = (distance: number): { point: THREE.Vector3; side: number } => {
        const t = Math.random();
        const point = curve.getPointAt(t);
        const tangent = curve.getTangentAt(t);
        const right = new THREE.Vector3().crossVectors(tangent, up).normalize();
        const side = Math.random() < 0.5 ? -1 : 1;
        return { point: point.addScaledVector(right, side * distance), side };
    };
    for (let i = 0; i < treeCount; i++) {
        const { point } = placeAside(sideOffset + 3 + Math.random() * 38);
        const scale = 0.7 + Math.random() * 1.1;
        dummy.rotation.set(0, Math.random() * Math.PI, 0);
        dummy.scale.setScalar(scale);
        dummy.position.set(point.x, 0.6 * scale - 0.3, point.z);
        dummy.updateMatrix();
        trunks.setMatrixAt(i, dummy.matrix);
        dummy.position.y = 2.7 * scale - 0.3;
        dummy.updateMatrix();
        foliage.setMatrixAt(i * 2, dummy.matrix);
        dummy.scale.setScalar(scale * 0.72);
        dummy.position.y = 4.1 * scale - 0.3;
        dummy.updateMatrix();
        foliage.setMatrixAt(i * 2 + 1, dummy.matrix);
    }
    for (let i = 0; i < rockCount; i++) {
        const { point } = placeAside(sideOffset + 1.5 + Math.random() * 14);
        const scale = 0.4 + Math.random() * 1.1;
        dummy.position.set(point.x, scale * 0.25 - 0.3, point.z);
        dummy.rotation.set(Math.random() * 3, Math.random() * 3, Math.random() * 3);
        dummy.scale.set(scale * 1.4, scale * 0.8, scale);
        dummy.updateMatrix();
        rocks.setMatrixAt(i, dummy.matrix);
    }
    scene.add(trunks, foliage, rocks);

    // Ciel : étoiles et lune rouge qui suivent la caméra
    const starCount = compact ? 900 : 2400;
    const starPositions = new Float32Array(starCount * 3);
    for (let i = 0; i < starCount; i++) {
        const theta = Math.random() * Math.PI * 2;
        const phi = Math.random() * 0.46 * Math.PI;
        starPositions[i * 3] = 300 * Math.sin(phi) * Math.cos(theta);
        starPositions[i * 3 + 1] = 12 + 300 * Math.cos(phi);
        starPositions[i * 3 + 2] = 300 * Math.sin(phi) * Math.sin(theta);
    }
    const starGeometry = new THREE.BufferGeometry();
    starGeometry.setAttribute('position', new THREE.BufferAttribute(starPositions, 3));
    const sky = new THREE.Group();
    const starMaterial = new THREE.PointsMaterial({ color: '#f5f3f4', size: compact ? 2.8 : 3.4, sizeAttenuation: false, fog: false, transparent: true, opacity: 1 });
    sky.add(new THREE.Points(starGeometry, starMaterial));
    const moonRed = makeGlowTexture('#e5383b');
    const moonInk = makeGlowTexture('#0b090a');
    const moonMaterial = new THREE.SpriteMaterial({ map: moonRed, blending: THREE.AdditiveBlending, depthWrite: false, fog: false, opacity: 0.7 });
    const moon = new THREE.Sprite(moonMaterial);
    moon.position.set(-60, 90, -260);
    moon.scale.setScalar(110);
    sky.add(moon);

    // Étoiles filantes : un trait qui traverse le ciel de temps en temps (désactivées si l'animation est réduite).
    type Shooter = { geometry: THREE.BufferGeometry; material: THREE.LineBasicMaterial; life: number; duration: number; head: THREE.Vector3; dir: THREE.Vector3 };
    const shooters: Shooter[] = reducedMotion
        ? []
        : Array.from({ length: compact ? 3 : 5 }, () => {
              const geometry = new THREE.BufferGeometry();
              geometry.setAttribute('position', new THREE.BufferAttribute(new Float32Array(6), 3));
              const material = new THREE.LineBasicMaterial({ color: '#f5f3f4', transparent: true, opacity: 0, fog: false, depthWrite: false });
              const line = new THREE.Line(geometry, material);
              line.frustumCulled = false;
              sky.add(line);

              return { geometry, material, life: 0, duration: 1, head: new THREE.Vector3(), dir: new THREE.Vector3() };
          });
    let nextShooter = 1;
    const updateShooters = (delta: number): void => {
        nextShooter -= delta;
        if (nextShooter <= 0) {
            const free = shooters.find((shooter) => shooter.life <= 0);
            if (free) {
                const theta = Math.random() * Math.PI * 2;
                const phi = (0.14 + Math.random() * 0.26) * Math.PI;
                free.head.set(270 * Math.sin(phi) * Math.cos(theta), 12 + 270 * Math.cos(phi), 270 * Math.sin(phi) * Math.sin(theta));
                free.dir.set(Math.random() - 0.5, -0.35 - Math.random() * 0.3, Math.random() - 0.5).normalize();
                free.duration = 0.8 + Math.random() * 0.5;
                free.life = free.duration;
            }
            nextShooter = 0.8 + Math.random() * 2.2;
        }
        for (const shooter of shooters) {
            if (shooter.life <= 0) {
                continue;
            }
            shooter.life -= delta;
            const t = clamp(1 - shooter.life / shooter.duration, 0, 1);
            shooter.head.addScaledVector(shooter.dir, 130 * delta);
            const tail = shooter.head.clone().addScaledVector(shooter.dir, -34);
            const attribute = shooter.geometry.getAttribute('position') as THREE.BufferAttribute;
            attribute.setXYZ(0, shooter.head.x, shooter.head.y, shooter.head.z);
            attribute.setXYZ(1, tail.x, tail.y, tail.z);
            attribute.needsUpdate = true;
            shooter.material.opacity = Math.sin(t * Math.PI);
        }
    };
    scene.add(sky);

    // Panneaux : un par étape décrite dans le HTML (data-sign-card), posés au bord de la route.
    const stepItems = [...container.querySelectorAll<HTMLElement>('[data-step-index]')];
    const cards: SignCard[] = stepItems.map((item, index) => {
        let data: Partial<SignCard>;
        try {
            data = JSON.parse(item.dataset.signCard ?? '{}') as Partial<SignCard>;
        } catch {
            data = {};
        }
        return {
            kind: data.kind ?? '',
            period: data.period ?? '',
            title: data.title ?? '',
            org: data.org ?? '',
            summary: data.summary ?? '',
            highlights: data.highlights ?? [],
            counter: data.counter ?? '',
            number: index + 1,
        };
    });
    const count = cards.length;
    const styles = getComputedStyle(document.documentElement);
    const fonts = {
        display: styles.getPropertyValue('--font-display').trim() || 'sans-serif',
        mono: styles.getPropertyValue('--font-mono').trim() || 'monospace',
    };
    await Promise.all([
        document.fonts.load(`400 40px ${fonts.display}`),
        document.fonts.load(`600 40px ${fonts.display}`),
        document.fonts.load(`700 40px ${fonts.display}`),
        document.fonts.load(`500 40px ${fonts.mono}`),
        document.fonts.load(`700 40px ${fonts.mono}`),
    ]).catch(() => undefined);

    // Chronologie du défilement : trajet, arrêt devant un panneau (la caméra va lire le panneau), trajet, etc.
    const HOLD = Math.min(0.13, 0.62 / Math.max(count, 1));
    const travelLength = (1 - count * HOLD) / (count + 1);
    const holdStart = (index: number): number => travelLength * (index + 1) + HOLD * index;
    const carStops = cards.map((_, index) => (count === 1 ? 0.5 : 0.15 + (0.7 * index) / (count - 1)));
    const CREEP = 0.006;
    const ease = (t: number): number => lerp(t, smooth(0, 1, t), 0.6);

    interface Pace {
        along: number;
        focus: number;
        index: number;
    }
    const paceAt = (p: number): Pace => {
        for (let index = 0; index < count; index++) {
            const start = holdStart(index);
            if (p < start) {
                const from = index === 0 ? 0 : (carStops[index - 1] ?? 0) + CREEP;
                const segment = index === 0 ? 0 : holdStart(index - 1) + HOLD;
                return { along: lerp(from, (carStops[index] ?? 0) - CREEP, ease((p - segment) / (start - segment))), focus: 0, index: -1 };
            }
            if (p <= start + HOLD) {
                const t = (p - start) / HOLD;
                return {
                    along: (carStops[index] ?? 0) + lerp(-CREEP, CREEP, t),
                    focus: smooth(0, 0.24, t) * (1 - smooth(0.76, 1, t)),
                    index,
                };
            }
        }
        const segment = holdStart(count - 1) + HOLD;
        const from = (carStops[count - 1] ?? 0) + CREEP;
        return { along: lerp(from, 1, ease(clamp((p - segment) / (1 - segment), 0, 1))), focus: 0, index: -1 };
    };

    const anisotropy = renderer.capabilities.getMaxAnisotropy();
    // Une texture de panneau à la fois, en rendant la main entre deux : le dessin des canevas ne fige pas la page.
    const signTextures: ReturnType<typeof makeSignTexture>[] = [];
    for (const card of cards) {
        signTextures.push(makeSignTexture(card, fonts, anisotropy));
        await yieldToMain();
    }
    const signs = cards.map((card, index) => {
        const sign = makeSign(signTextures[index] ?? makeSignTexture(card, fonts, anisotropy), glowTexture);
        const u = U_START + ((carStops[index] ?? 0.5) + 0.014) * U_SPAN;
        const point = curve.getPointAt(u);
        const heading = curve.getTangentAt(u);
        const right = new THREE.Vector3().crossVectors(heading, up).normalize();
        const side = index % 2 === 0 ? 1 : -1;
        sign.group.position.copy(point).addScaledVector(right, side * SIGN_LATERAL);
        sign.group.position.y = -0.1;
        // Le panneau fait face aux voitures qui arrivent, légèrement tourné vers la route.
        const facing = heading.clone().multiplyScalar(-0.82).addScaledVector(right, -side * 0.57).normalize();
        sign.group.lookAt(sign.group.position.clone().add(facing));
        scene.add(sign.group);
        return { ...sign, facing };
    });

    await yieldToMain();

    // Voiture
    const rig = await loadCar(model);
    await yieldToMain();
    // `car` suit la route ; `body` (caisse + roues) tangue, roule et dérape à l'intérieur.
    const body = rig.holder;
    const car = new THREE.Group();
    car.add(body);
    body.traverse((object) => {
        if ((object as THREE.Mesh).isMesh) {
            object.castShadow = true;
        }
    });
    scene.add(car);

    const shadow = new THREE.Mesh(
        new THREE.PlaneGeometry(CAR_LENGTH * 1.25, CAR_LENGTH * 0.62),
        new THREE.MeshBasicMaterial({ map: makeShadowTexture(), transparent: true, depthWrite: false, opacity: 0.55 }),
    );
    shadow.rotation.x = -Math.PI / 2;
    shadow.position.y = 0.03;
    car.add(shadow);

    // Phares : une source par phare, à la position réelle du bloc optique (comme les feux arrière).
    const headGlow = makeGlowTexture('#fff1e0');
    for (const light of rig.headLights) {
        const beam = new THREE.SpotLight('#fff1e0', 150, 60, 0.5, 0.6, 1.6);
        beam.position.copy(light);
        beam.target.position.set(light.x * 0.7, 0, -18);
        const flare = new THREE.Sprite(new THREE.SpriteMaterial({ map: headGlow, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0.7 }));
        flare.position.copy(light).add(new THREE.Vector3(0, 0, -0.05));
        flare.scale.setScalar(0.6);
        car.add(beam, beam.target, flare);
    }
    const tailGlow = makeGlowTexture('#ff2a2e');
    for (const light of rig.tailLights) {
        const lamp = new THREE.PointLight('#ff2a2e', 1.4, 4.5, 2);
        lamp.position.copy(light);
        lamp.visible = !compact;
        const flare = new THREE.Sprite(new THREE.SpriteMaterial({ map: tailGlow, blending: THREE.AdditiveBlending, depthWrite: false, opacity: 0.8 }));
        flare.position.copy(light).add(new THREE.Vector3(0, 0, 0.05));
        flare.scale.setScalar(0.7);
        car.add(lamp, flare);
    }

    // État
    const state = {
        target: 0,
        progress: 0,
        yaw: 0,
        pitch: 0,
        dragging: false,
        visible: true,
        elapsed: 0,
        along: 0,
        focus: 0,
        focusIndex: -1,
        activeStep: -1,
        speed: 0,
        accel: 0,
        curvature: 0,
        steer: 0,
        slip: 0,
        roll: 0,
        pitch2: 0,
        orbit: 0,
        orbitRate: 0,
        idle: 0,
        travelled: 0,
        kmh: 0,
    };
    let animationFrame: number | undefined;
    const clock = new THREE.Clock();

    const tangent = new THREE.Vector3();
    const position = new THREE.Vector3();
    const desired = new THREE.Vector3();
    const lookAt = new THREE.Vector3();
    const smoothedLook = new THREE.Vector3();
    let cameraReady = false;

    const scrollProgress = (): number => {
        const rect = container.getBoundingClientRect();
        const runway = Math.max(rect.height - window.innerHeight, 1);
        return clamp(-rect.top / runway, 0, 1);
    };

    const hudCount = container.querySelector<HTMLElement>('[data-journey-count]');
    const hudDots = [...container.querySelectorAll<HTMLElement>('[data-journey-dot]')];
    const speedo = container.querySelector<HTMLElement>('[data-journey-speedo]');
    const speedoValue = container.querySelector<HTMLElement>('[data-speedo-value]');
    let shownKmh = -1;
    const alongToMeters = U_SPAN * curve.getLength();
    const tangentAhead = new THREE.Vector3();
    const headingOf = (vector: THREE.Vector3): number => Math.atan2(-vector.x, -vector.z);
    const wrapAngle = (angle: number): number => angle - Math.PI * 2 * Math.round(angle / (Math.PI * 2));

    /** Courbure signée de la route (rad/m, > 0 = virage à gauche) à l'abscisse `u`. */
    const curvatureAt = (u: number): number => {
        const step = 0.002;
        curve.getTangentAt(clamp(u, 0, 1 - step), tangent);
        curve.getTangentAt(clamp(u, 0, 1 - step) + step, tangentAhead);
        return wrapAngle(headingOf(tangentAhead) - headingOf(tangent)) / (step * curve.getLength());
    };

    const placeCar = (delta: number): void => {
        const u = U_START + state.along * U_SPAN;
        curve.getPointAt(u, position);
        curve.getTangentAt(u, tangent);

        car.position.copy(position);
        car.position.y = 0.02;
        car.lookAt(car.position.clone().sub(tangent));

        // Les roues tournent selon la distance réellement parcourue (dans les deux sens).
        for (const wheel of rig.wheels) {
            wheel.pivot.rotation.x -= state.travelled / wheel.radius;
        }

        // Dynamique de la caisse : le braquage suit la courbure, la caisse roule vers l'extérieur du virage,
        // plonge au freinage, se cabre à l'accélération et part en dérapage quand l'accélération latérale devient forte.
        const lateral = state.curvature * state.speed * state.speed;
        const slipTarget = reducedMotion ? 0 : Math.sign(lateral) * clamp((Math.abs(lateral) - 6) * 0.016, 0, 0.2);
        const steerTarget = clamp(Math.atan(WHEEL_BASE * state.curvature) * (Math.abs(state.speed) > 0.3 ? 1 : 0) - slipTarget * 0.8, -0.55, 0.55);
        const rollTarget = clamp(-lateral * 0.0034, -0.055, 0.055);
        const pitchTarget = clamp(state.accel * 0.0017, -0.04, 0.03);
        state.steer = lerp(state.steer, steerTarget, damp(9, delta));
        state.slip = lerp(state.slip, slipTarget, damp(5, delta));
        state.roll = lerp(state.roll, rollTarget, damp(6, delta));
        state.pitch2 = lerp(state.pitch2, pitchTarget, damp(6, delta));
        body.rotation.set(state.pitch2, state.slip, state.roll);
        for (const wheel of rig.wheels) {
            if (wheel.front) {
                wheel.pivot.rotation.y = state.steer;
            }
        }
    };

    const signLook = new THREE.Vector3();
    const signEye = new THREE.Vector3();
    /** Pose de la caméra face au panneau : assez loin pour le voir en entier, quel que soit le format d'écran. */
    const signPose = (index: number, aspect: number): void => {
        const sign = signs[index];
        if (!sign) {
            return;
        }
        const vFov = THREE.MathUtils.degToRad(36);
        const hFov = 2 * Math.atan(Math.tan(vFov / 2) * aspect);
        const distance = Math.max(
            SIGN_HEIGHT / (0.6 * 2 * Math.tan(vFov / 2)),
            SIGN_WIDTH / (0.78 * 2 * Math.tan(hFov / 2)),
        );
        signLook.copy(sign.group.position).setY(SIGN_CENTER_Y - 0.1);
        signEye.copy(sign.group.position).addScaledVector(sign.facing, distance).setY(Math.min(SIGN_CENTER_Y - 0.5, 4.3));
    };

    // Portrait : la voiture descend dans le tiers inférieur de l'écran (décalage de la fenêtre de projection) ;
    // pendant la lecture d'un panneau, le cadre remonte pour que le panneau reste au-dessus de la feuille d'étape.
    const view = { width: 1, height: 1 };
    const PORTRAIT_FOV = 54;
    const CAR_FRAME_WIDTH = 3.7; // demi-largeur visible voulue autour de la voiture, en unités de scène
    // Même seuil que mobile.css : c'est lui qui affiche la feuille d'étape en bas de l'écran.
    const narrowLayout = window.matchMedia('(width <= 44rem)');
    const isPortrait = (): boolean => narrowLayout.matches;
    const frameView = (): void => {
        if (!isPortrait()) {
            if (camera.view?.enabled) {
                camera.clearViewOffset();
            }
            return;
        }
        const shift = lerp(-0.03, 0.12, state.focus);
        camera.setViewOffset(view.width, view.height, 0, shift * view.height, view.width, view.height);
    };

    const placeCamera = (delta: number): void => {
        const p = state.progress;
        const lead = Math.max(travelLength * 0.9, 0.02);
        const intro = smooth(0, lead, p);
        const outro = smooth(1 - lead, 1, p);
        const free = 1 - state.focus;
        // Azimut autour de la voiture (0 = derrière) : 3/4 avant → chasse → profil
        const azimuth = lerp(2.3, 0.3, intro) + lerp(0, 1.25, outro) + (state.yaw + state.orbit) * free;
        let distance = lerp(9.2, 8.4, intro) - 1.2 * outro;
        if (isPortrait()) {
            // Écran étroit : on recule jusqu'à ce que la voiture (≈ 4,7 u de long) tienne en entier dans la largeur.
            const fit = CAR_FRAME_WIDTH / (Math.tan((PORTRAIT_FOV * Math.PI) / 360) * Math.max(camera.aspect, 0.3));
            distance = Math.max(distance, fit);
        }
        const bob = Math.sin(state.elapsed * 0.35) * 0.35 * clamp(state.orbitRate / ORBIT_SPEED, 0, 1);
        const height = clamp(lerp(1.7, 2.5, intro) + state.pitch * free + bob * free, 0.5, 6);

        const rear = tangent.clone().multiplyScalar(-1);
        rear.applyAxisAngle(up, azimuth);
        desired.copy(car.position).addScaledVector(rear, distance).setY(height);

        const aimAhead = 2.4 * (1 - clamp(Math.abs(azimuth), 0, 1.5) / 1.5);
        lookAt.copy(car.position).addScaledVector(tangent, aimAhead).setY(0.8);

        const baseFov = isPortrait() ? PORTRAIT_FOV : 42;
        let fov = baseFov;
        if (state.focus > 0 && state.focusIndex >= 0) {
            signPose(state.focusIndex, camera.aspect);
            const k = smooth(0, 1, state.focus);
            desired.lerp(signEye, k);
            lookAt.lerp(signLook, k);
            fov = lerp(baseFov, 36, k);
        }

        if (!cameraReady || reducedMotion) {
            camera.position.copy(desired);
            smoothedLook.copy(lookAt);
            cameraReady = true;
        } else {
            camera.position.lerp(desired, damp(9, delta));
            smoothedLook.lerp(lookAt, damp(12, delta));
        }
        camera.lookAt(smoothedLook);

        const kick = clamp(Math.abs(state.speed) / MAX_SPEED, 0, 1);
        camera.fov = lerp(camera.fov, fov + kick * 5 * free, damp(5, delta));
        camera.updateProjectionMatrix();
        frameView();
    };

    const updateLights = (): void => {
        rim.position.copy(car.position).add(new THREE.Vector3(-6, 4, 5));
        rim.target.position.copy(car.position);
        key.position.copy(car.position).add(new THREE.Vector3(5, 8, -4));
        key.target.position.copy(car.position);
        sky.position.copy(camera.position);
    };

    const sheet = container.querySelector<HTMLElement>('[data-journey-sheet]');
    const sheetPeriod = sheet?.querySelector<HTMLElement>('[data-sheet-period]');
    const sheetTitle = sheet?.querySelector<HTMLElement>('[data-sheet-title]');
    const sheetOrg = sheet?.querySelector<HTMLElement>('[data-sheet-org]');
    const sheetDots = [...(sheet?.querySelectorAll<HTMLElement>('[data-sheet-dot]') ?? [])];
    const nextButton = sheet?.querySelector<HTMLButtonElement>('[data-journey-next]');
    const nextLabel = sheet?.querySelector<HTMLElement>('[data-journey-next-label]');
    const nextArrow = sheet?.querySelector<HTMLElement>('[data-journey-next-arrow]');

    const updateSheet = (active: number): void => {
        const card = cards[active];
        if (!card) {
            return;
        }
        if (sheetPeriod) {
            sheetPeriod.textContent = [card.period, card.counter].filter(Boolean).join(' · ');
        }
        if (sheetTitle) {
            sheetTitle.textContent = card.title;
        }
        if (sheetOrg) {
            sheetOrg.textContent = card.org;
            sheetOrg.hidden = card.org === '';
        }
        sheetDots.forEach((dot, index) => {
            dot.classList.toggle('is-active', index === active);
            dot.classList.toggle('is-done', index < active);
        });
        const last = active >= count - 1;
        if (nextLabel) {
            nextLabel.textContent = (last ? sheet?.dataset.labelEnd : sheet?.dataset.labelNext) ?? '';
        }
        if (nextArrow) {
            nextArrow.textContent = last ? '↓' : '→';
        }
    };

    // « Étape suivante » fait défiler jusqu'à l'arrêt devant le panneau suivant (la voiture rattrape ensuite le défilement).
    nextButton?.addEventListener('click', () => {
        const behavior: ScrollBehavior = reducedMotion ? 'auto' : 'smooth';
        const index = state.activeStep + 1;
        if (index >= count) {
            (document.getElementById('competences') ?? container.nextElementSibling)?.scrollIntoView({ behavior });
            return;
        }
        const rect = container.getBoundingClientRect();
        const runway = Math.max(rect.height - window.innerHeight, 1);
        window.scrollTo({ top: window.scrollY + rect.top + (holdStart(index) + HOLD / 2) * runway, behavior });
    });

    const updateSteps = (): void => {
        let active = 0;
        let best = Infinity;
        for (let index = 0; index < count; index++) {
            const distance = Math.abs(state.progress - (holdStart(index) + HOLD / 2));
            if (distance < best) {
                best = distance;
                active = index;
            }
        }
        if (active !== state.activeStep) {
            state.activeStep = active;
            container.dataset.step = String(active);
            stepItems.forEach((item, index) => item.classList.toggle('is-active', index === active));
            hudDots.forEach((dot, index) => {
                dot.classList.toggle('is-active', index === active);
                dot.classList.toggle('is-done', index < active);
            });
            if (hudCount) {
                hudCount.textContent = cards[active]?.counter ?? '';
            }
            updateSheet(active);
        }
        container.dataset.moving = state.progress > 0.02 ? 'true' : 'false';
        container.dataset.focus = state.focus > 0.25 ? 'true' : 'false';
        container.style.setProperty('--journey', state.progress.toFixed(4));
        signs.forEach((sign, index) => {
            const lit = index === state.focusIndex ? state.focus : 0;
            sign.face.color.setScalar(0.82 + 0.18 * lit);
            sign.glow.material.opacity = 0.35 + 0.5 * lit;
        });
    };

    // Fumée : un petit lot de sprites réutilisés (budget réduit sur mobile), émis par les roues arrière.
    const SMOKE_COUNT = compact ? 36 : 96;
    const smokeTexture = canvasTexture(64, 64, (ctx) => {
        const gradient = ctx.createRadialGradient(32, 32, 0, 32, 32, 32);
        gradient.addColorStop(0, 'rgba(255,255,255,0.9)');
        gradient.addColorStop(0.5, 'rgba(255,255,255,0.35)');
        gradient.addColorStop(1, 'rgba(255,255,255,0)');
        ctx.fillStyle = gradient;
        ctx.fillRect(0, 0, 64, 64);
    });
    interface Puff {
        sprite: THREE.Sprite;
        life: number;
        duration: number;
        velocity: THREE.Vector3;
        from: number;
        to: number;
        alpha: number;
    }
    const puffs: Puff[] = Array.from({ length: SMOKE_COUNT }, () => {
        const sprite = new THREE.Sprite(new THREE.SpriteMaterial({ map: smokeTexture, color: '#c9c2c4', transparent: true, depthWrite: false, opacity: 0 }));
        sprite.visible = false;
        scene.add(sprite);
        return { sprite, life: 0, duration: 1, velocity: new THREE.Vector3(), from: 0.4, to: 2, alpha: 0.3 };
    });
    let puffCursor = 0;
    let emitBudget = 0;
    const rearWheels = rig.wheels.filter((wheel) => !wheel.front);
    const wheelWorld = new THREE.Vector3();
    const backward = new THREE.Vector3();

    const emitSmoke = (delta: number, intensity: number): void => {
        emitBudget += intensity * (compact ? 34 : 62) * delta;
        backward.copy(tangent).negate();
        while (emitBudget >= 1 && rearWheels.length > 0) {
            emitBudget -= 1;
            const wheel = rearWheels[puffCursor % rearWheels.length];
            const puff = puffs[puffCursor % puffs.length];
            puffCursor++;
            if (!wheel || !puff) {
                break;
            }
            wheelWorld.copy(wheel.pivot.position).setY(0.12);
            body.localToWorld(wheelWorld);
            puff.sprite.position.copy(wheelWorld);
            puff.velocity.set((Math.random() - 0.5) * 1.2, 0.5 + Math.random() * 0.8, (Math.random() - 0.5) * 1.2).addScaledVector(backward, state.speed * 0.12);
            puff.duration = puff.life = 0.9 + Math.random() * 0.8;
            puff.from = 0.35 + Math.random() * 0.25;
            puff.to = 1.6 + intensity * 1.4 + Math.random() * 0.8;
            puff.alpha = 0.18 + 0.3 * Math.min(intensity, 1);
            puff.sprite.visible = true;
        }
    };
    const updateSmoke = (delta: number): void => {
        for (const puff of puffs) {
            if (puff.life <= 0) {
                continue;
            }
            puff.life -= delta;
            if (puff.life <= 0) {
                puff.sprite.visible = false;
                continue;
            }
            const t = 1 - puff.life / puff.duration;
            puff.sprite.position.addScaledVector(puff.velocity, delta);
            puff.velocity.multiplyScalar(Math.exp(-1.6 * delta));
            puff.sprite.scale.setScalar(lerp(puff.from, puff.to, t));
            puff.sprite.material.opacity = puff.alpha * (1 - t) * smooth(0, 0.12, t);
        }
    };

    const updateSpeedo = (): void => {
        if (!speedo) {
            return;
        }
        const kmh = Math.round(Math.abs(state.speed) * 3.6);
        if (kmh !== shownKmh) {
            shownKmh = kmh;
            if (speedoValue) {
                speedoValue.textContent = String(kmh);
            }
        }
        state.kmh = lerp(state.kmh, Math.abs(state.speed) * 3.6, 0.3);
        speedo.style.setProperty('--speed', clamp(state.kmh / GAUGE_MAX_KMH, 0, 1).toFixed(3));
    };

    let previousTarget = 0;
    // Premier rendu : la voiture apparaît directement à la position du défilement, sans rejouer le trajet depuis le départ.
    let needsSnap = true;
    const update = (delta: number): void => {
        state.elapsed += delta;
        state.target = scrollProgress();
        const scrolled = Math.abs(state.target - previousTarget) > 0.00002;
        previousTarget = state.target;

        // Saut instantané (lien d'ancre, retour sur la section) : on se place directement, sans rejouer le trajet.
        if (needsSnap || Math.abs(state.target - state.progress) > 0.35) {
            needsSnap = false;
            state.progress = state.target;
            state.along = paceAt(state.progress).along;
            state.speed = 0;
            state.accel = 0;
            state.travelled = 0;
        }
        if (reducedMotion) {
            state.progress = state.target;
            state.along = paceAt(state.progress).along;
            state.speed = 0;
            state.accel = 0;
            state.travelled = 0;
        } else {
            // La progression rattrape le défilement avec une vitesse plafonnée : la voiture ne s'échappe jamais de l'écran.
            const limit = MAX_PROGRESS_SPEED * delta;
            state.progress += clamp((state.target - state.progress) * damp(5, delta), -limit, limit);

            // La voiture est liée à la progression ; sa vitesse (compteur, dynamique, fumée) est mesurée sur son déplacement réel.
            const previousAlong = state.along;
            state.along = paceAt(state.progress).along;
            state.travelled = (state.along - previousAlong) * alongToMeters;
            const previousSpeed = state.speed;
            const measured = clamp(state.travelled / Math.max(delta, 0.001), -MAX_SPEED, MAX_SPEED);
            state.speed = lerp(state.speed, measured, damp(10, delta));
            state.accel = lerp(state.accel, (state.speed - previousSpeed) / Math.max(delta, 0.001), damp(8, delta));
        }
        if (!state.dragging) {
            state.yaw *= 1 - damp(0.9, delta);
            state.pitch *= 1 - damp(1.2, delta);
        }

        // Caméra au repos : orbite lente après un court délai sans défilement ni interaction, reprise douce dès que l'on bouge.
        const pace = paceAt(state.progress);
        state.focus = pace.focus;
        state.focusIndex = pace.index;
        if (scrolled || state.dragging || Math.abs(state.speed) > 0.5) {
            state.idle = 0;
        } else {
            state.idle += delta;
        }
        const orbiting = !reducedMotion && state.idle > ORBIT_DELAY && state.focus < 0.05;
        state.orbitRate = lerp(state.orbitRate, orbiting ? ORBIT_SPEED : 0, damp(orbiting ? 0.8 : 3, delta));
        state.orbit = wrapAngle(state.orbit + state.orbitRate * delta);
        if (!orbiting) {
            state.orbit *= 1 - damp(1.6, delta);
        }

        state.curvature = lerp(state.curvature, curvatureAt(U_START + state.along * U_SPAN), damp(10, delta));

        placeCar(delta);
        placeCamera(delta);
        updateLights();
        updateSteps();
        updateSpeedo();
        updateShooters(delta);

        // Fumée : dérapage marqué, forte accélération, freinage appuyé.
        const slide = clamp((Math.abs(state.slip) - 0.02) / 0.12, 0, 1);
        const launch = clamp((state.accel - 5) / 9, 0, 1) * clamp(1 - Math.abs(state.speed) / 18, 0, 1);
        const brake = clamp((-state.accel - 12) / 8, 0, 1) * clamp(Math.abs(state.speed) / 14, 0, 1);
        const cruise = clamp((Math.abs(state.speed) - 10) / 20, 0, 1) * 0.3;
        emitSmoke(delta, Math.max(slide, launch * 0.8, brake * 0.6, cruise));
        updateSmoke(delta);
    };

    // Aucun rendu avant la fin du montage (shaders compilés), même si le visiteur défile pendant la préparation.
    let mounted = false;
    const render = (): void => {
        animationFrame = undefined;
        if (!mounted || !state.visible) {
            return;
        }

        update(Math.min(clock.getDelta(), 0.05));
        renderer.render(scene, camera);

        if (!reducedMotion || state.dragging) {
            animationFrame = requestAnimationFrame(render);
        }
    };

    const wake = (): void => {
        if (state.visible && animationFrame === undefined) {
            clock.getDelta();
            render();
        }
    };

    // Thème clair ou sombre : ciel, brouillard, sol, relief et étoiles suivent le choix du visiteur.
    const applyTheme = (): void => {
        const palette = isLightTheme() ? PALETTES.light : PALETTES.dark;
        (scene.background as THREE.Color).set(palette.sky);
        const fog = scene.fog as THREE.Fog;
        fog.color.set(palette.sky);
        fog.near = palette.fogNear;
        fog.far = palette.fogFar;
        groundMaterial.color.set(palette.ground);
        for (const material of themedShoulders) {
            material.color.set(palette.shoulder);
        }
        mountainMaterial.color.set(palette.mountain);
        treeMaterial.color.set(palette.tree);
        trunkMaterial.color.set(palette.trunk);
        rockMaterial.color.set(palette.rock);
        starMaterial.color.set(palette.star);
        starMaterial.opacity = palette.starOpacity;
        shooters.forEach((shooter) => shooter.material.color.set(palette.star));
        moonMaterial.map = palette.moonAdditive ? moonRed : moonInk;
        moonMaterial.blending = palette.moonAdditive ? THREE.AdditiveBlending : THREE.NormalBlending;
        moonMaterial.opacity = palette.moonOpacity;
        moonMaterial.needsUpdate = true;
        puffs.forEach((puff) => puff.sprite.material.color.set(isLightTheme() ? '#6f686a' : '#c9c2c4'));
        hemi.color.set(palette.hemiSky);
        hemi.groundColor.set(palette.hemiGround);
        hemi.intensity = palette.hemiIntensity;
        wake();
    };
    applyTheme();
    const themeObserver = new MutationObserver(applyTheme);
    themeObserver.observe(document.documentElement, { attributes: true, attributeFilter: ['data-theme'] });
    const schemeQuery = window.matchMedia('(prefers-color-scheme: light)');
    schemeQuery.addEventListener('change', applyTheme);

    const resize = (): void => {
        const width = Math.max(canvasHost.clientWidth, 1);
        const height = Math.max(canvasHost.clientHeight, 1);
        renderer.setSize(width, height, false);
        view.width = width;
        view.height = height;
        camera.aspect = width / height;
        camera.updateProjectionMatrix();
    };

    // Interaction : glisser pour tourner autour de la voiture (le défilement vertical reste libre au toucher)
    let lastX = 0;
    let lastY = 0;
    const stage = canvasHost;
    stage.addEventListener('pointerdown', (event) => {
        if (event.pointerType === 'mouse' && event.button !== 0) {
            return;
        }
        state.dragging = true;
        lastX = event.clientX;
        lastY = event.clientY;
        stage.setPointerCapture(event.pointerId);
        container.dataset.dragged = 'true';
        wake();
    });
    stage.addEventListener('pointermove', (event) => {
        if (!state.dragging) {
            return;
        }
        state.yaw -= (event.clientX - lastX) * 0.007;
        state.pitch = clamp(state.pitch + (event.clientY - lastY) * 0.012, -1, 3);
        lastX = event.clientX;
        lastY = event.clientY;
    });
    const endDrag = (event: PointerEvent): void => {
        state.dragging = false;
        if (stage.hasPointerCapture(event.pointerId)) {
            stage.releasePointerCapture(event.pointerId);
        }
        wake();
    };
    stage.addEventListener('pointerup', endDrag);
    stage.addEventListener('pointercancel', endDrag);

    // Visibilité : contrôle géométrique au défilement (fiable même quand l'IntersectionObserver est silencieux).
    const checkVisibility = (): void => {
        if (!mounted) {
            return;
        }
        const rect = container.getBoundingClientRect();
        const wasVisible = state.visible;
        state.visible = rect.bottom > 0 && rect.top < window.innerHeight && container.dataset.view !== 'list';
        if (state.visible && !wasVisible) {
            needsSnap = true;
        }
        if (state.visible) {
            wake();
        } else if (animationFrame !== undefined) {
            cancelAnimationFrame(animationFrame);
            animationFrame = undefined;
        }
    };
    container.addEventListener('journey-view', checkVisibility);
    window.addEventListener('scroll', checkVisibility, { passive: true });
    window.addEventListener('resize', checkVisibility, { passive: true });

    const resizeObserver = new ResizeObserver(() => {
        resize();
        if (reducedMotion) {
            wake();
        }
    });
    resizeObserver.observe(canvasHost);
    resize();
    // Textures envoyées au GPU par petits lots avant le premier rendu, qui sinon les téléverse toutes d'un coup.
    const textures = new Set<THREE.Texture>();
    scene.traverse((object) => {
        const material = (object as THREE.Mesh).material as THREE.Material | THREE.Material[] | undefined;
        for (const item of Array.isArray(material) ? material : material ? [material] : []) {
            for (const value of Object.values(item)) {
                if (value instanceof THREE.Texture) {
                    textures.add(value);
                }
            }
        }
    });
    let uploaded = 0;
    for (const texture of textures) {
        renderer.initTexture(texture);
        uploaded += 1;
        if (uploaded % 3 === 0) {
            await yieldToMain();
        }
    }
    // Shaders compilés en tâche de fond (KHR_parallel_shader_compile) : le premier rendu ne fige plus la page.
    await renderer.compileAsync(scene, camera).catch(() => undefined);
    mounted = true;
    checkVisibility();
    if (animationFrame === undefined && state.visible) {
        render();
    }
};
